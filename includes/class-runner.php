<?php
/**
 * The background runner (spec 6.5): WP-Cron passes that re-send out-of-date
 * articles and refresh similar-article suggestions.
 *
 * Triggers only schedule a pass (no network, no post query beyond the post
 * they are given) and never throw: they run inside other plugins' requests.
 * A pass runs inside one catch-all with the run lock released in `finally`.
 * The runner never writes to a post: only post meta, options, transients and
 * cron events.
 *
 * Cron writes (decision 9): core caches the `cron` option per request and
 * writes the whole array back from that cache, so every runner write to it is
 * preceded by refresh_cron_cache(), and schedule() reads the row fresh.
 */

defined( 'ABSPATH' ) || exit;

class AI4D_Topics_Runner {

    const HOOK          = 'ai4d_topics_runner';
    const DAILY_HOOK    = 'ai4d_topics_daily';
    const TAXONOMY_HOOK = 'ai4d_topics_taxonomy_refresh';
    const STATE_OPTION  = 'ai4d_topics_runner_state';

    // A consultation-structure change waits this long, so a page switched to
    // draft and back while being edited makes one pass (spec 4.3).
    const STRUCTURE_DELAY = 300;

    // Pass statuses.
    const DONE           = 'done';
    const MORE           = 'more';
    const BUSY           = 'busy';
    const PAUSED         = 'paused';
    const INACTIVE       = 'inactive';
    const NOT_CONFIGURED = 'not_configured';
    const DRY_RUN        = 'dry_run';
    const LATE           = 'late';
    const NO_PROGRESS    = 'no_progress';
    const ERROR          = 'error';

    // A call starts only while (seconds since the request began) + its timeout <= this.
    const TIME_LIMIT       = 45;
    const BATCH            = 200;
    const SHORT_WAIT       = 60;  // lock held, failed last call, late pass; the shortest wait
    const NO_PROGRESS_WAIT = 900;
    const FAILURE_PAUSE    = 900;
    const MAX_FAILURES     = 3;
    const STREAK_LENGTH    = 3;
    const LATE_FORCE_AT    = 3;
    // Fallback event, systemic-refusal pause and suggestions pause, by level.
    const PAUSE_STEPS = array( 900, 3600, 21600 );

    // Changes to these settings make every article's suggestions due (spec 6.6).
    const SIMILAR_KEYS = array( 'similar_show', 'similar_min_percentile', 'similar_same_show', 'similar_same_min_percentile', 'connection_mode', 'backend_url', 'toolkit_key', 'gateway_url', 'gateway_key' );

    /** True while a pass runs in this request; reset in run_pass()'s finally. */
    private static $in_pass = false;

    private $extractor;
    private $suggestions;
    private $clock;

    public function __construct( ?AI4D_Topics_Extractor $extractor = null, ?AI4D_Topics_Suggestions $suggestions = null, ?callable $clock = null ) {
        $this->extractor   = $extractor ?: new AI4D_Topics_Extractor();
        $this->suggestions = $suggestions ?: new AI4D_Topics_Suggestions( null, $this->extractor );
        $this->clock       = $clock ?: function () {
            return microtime( true );
        };
    }

    public function register_hooks(): void {
        // Triggers (decision 24: the post type is checked when they fire).
        add_action( 'save_post', array( $this, 'on_save_post' ), 10, 2 );
        add_action( 'transition_post_status', array( $this, 'on_transition_post_status' ), 10, 3 );
        add_action( 'trashed_post', array( $this, 'on_post_id' ), 10, 1 );
        add_action( 'untrashed_post', array( $this, 'on_post_id' ), 10, 1 );
        add_action( 'deleted_post', array( $this, 'on_deleted_post' ), 10, 2 );
        add_action( 'post_updated', array( $this, 'on_post_updated' ), 10, 3 );
        add_action( 'set_object_terms', array( $this, 'on_set_object_terms' ), 10, 4 );
        add_action( 'ai4d_topics_sent', array( $this, 'on_sent' ), 10, 1 );

        // Settings saves (decision 20). Runner state lives in its own options.
        add_filter( 'pre_update_option_' . AI4D_Topics_Settings::OPTION_KEY, array( $this, 'on_settings_pre_update' ), 10, 2 );
        add_action( 'update_option_' . AI4D_Topics_Settings::OPTION_KEY, array( $this, 'on_settings_updated' ), 10, 2 );
        add_action( 'add_option_' . AI4D_Topics_Settings::OPTION_KEY, array( $this, 'on_settings_added' ), 10, 2 );

        // Cron callbacks take no arguments (decision 14).
        add_action( self::HOOK, array( $this, 'on_runner_event' ), 10, 0 );
        add_action( self::DAILY_HOOK, array( $this, 'on_daily_event' ), 10, 0 );
        add_action( 'init', array( $this, 'on_init' ), 10, 0 );
    }

    // ------------------------------------------------------------- triggers

    public function on_save_post( $post_id, $post = null ): void {
        $this->trigger( $post instanceof WP_Post ? $post : $post_id );
        $this->structure_trigger( $post instanceof WP_Post ? $post : $post_id );
    }

    public function on_transition_post_status( $new_status, $old_status, $post ): void {
        $publish_change = $new_status !== $old_status && ( $new_status === 'publish' || $old_status === 'publish' );
        $this->trigger( $post, $publish_change );
        $this->structure_trigger( $post );
    }

    public function on_post_id( $post_id ): void {
        $this->trigger( $post_id );
        $this->structure_trigger( $post_id );
    }

    public function on_deleted_post( $post_id, $post = null ): void {
        // A force-delete fires no transition_post_status: a published article going away changes its neighbours' lists.
        $this->trigger( $post instanceof WP_Post ? $post : $post_id, $post instanceof WP_Post && $post->post_status === 'publish' );
        $this->structure_trigger( $post instanceof WP_Post ? $post : $post_id );
    }

    /**
     * A page moved into or out of the consultation parent (spec 4.3 case 2).
     * Fires for every update of every post, so it returns at once unless one
     * side is a page. The after-post is not checked again: a move out is
     * caught here only. Never throws.
     */
    public function on_post_updated( $post_id, $post_after = null, $post_before = null ): void {
        try {
            $after  = $post_after instanceof WP_Post && $post_after->post_type === 'page' ? $post_after : null;
            $before = $post_before instanceof WP_Post && $post_before->post_type === 'page' ? $post_before : null;
            if ( $after === null && $before === null ) {
                return;
            }
            if ( $post_after instanceof WP_Post && ( wp_is_post_revision( $post_after ) || wp_is_post_autosave( $post_after ) ) ) {
                return;
            }
            $settings = AI4D_Topics_Settings::get_all();
            $parent   = (int) ( $settings['consultation_parent_page'] ?? 0 );
            if ( $parent <= 0 ) {
                return;
            }
            if ( ( $after !== null && (int) $after->post_parent === $parent )
                || ( $before !== null && (int) $before->post_parent === $parent ) ) {
                self::schedule_structure_pass( $settings );
            }
        } catch ( \Throwable $e ) {
            self::log_error( 'runner structure trigger failed', $e, is_numeric( $post_id ) ? (int) $post_id : 0 );
        }
    }

    public function on_set_object_terms( $object_id, $terms = null, $tt_ids = null, $taxonomy = '' ): void {
        if ( $taxonomy !== 'post_tag' ) {
            return;
        }
        $this->trigger( $object_id );
    }

    /** Schedule a pass for a change to a processed post. Never throws. */
    private function trigger( $post, bool $publish_change = false ): void {
        try {
            if ( ! ( $post instanceof WP_Post ) ) {
                $post = is_numeric( $post ) ? get_post( (int) $post ) : null;
            }
            if ( ! ( $post instanceof WP_Post ) ) {
                return;
            }
            $settings = AI4D_Topics_Settings::get_all();
            if ( ! in_array( $post->post_type, AI4D_Topics_Settings::processed_types( $settings ), true ) ) {
                return;
            }
            if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
                return;
            }
            if ( ! AI4D_Topics_Settings::runner_active( $settings ) ) {
                return;
            }
            if ( $publish_change && ! empty( $settings['similar_same_show'] ) ) {
                // Option write only: no HTTP, no consultation lookup on the save path.
                AI4D_Topics_Suggestions::mark_all_for_refresh();
            }
            self::schedule( 0 );
        } catch ( \Throwable $e ) {
            self::log_error( 'runner trigger failed', $e, ( $post instanceof WP_Post ) ? (int) $post->ID : 0 );
        }
    }

    /**
     * Schedule a delayed pass for a change to the consultation structure
     * (spec 4.3 cases 1, 3, 4): a page directly under the consultation parent,
     * the parent page itself, or any synced pattern. Reads only the post and
     * the settings (the raw parent value, plan decision 1); no consultation
     * lookup, no refresh marker. Never throws.
     */
    private function structure_trigger( $post ): void {
        try {
            if ( ! ( $post instanceof WP_Post ) ) {
                $post = is_numeric( $post ) ? get_post( (int) $post ) : null;
            }
            if ( ! ( $post instanceof WP_Post ) ) {
                return;
            }
            if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
                return;
            }
            $settings = AI4D_Topics_Settings::get_all();
            $parent   = (int) ( $settings['consultation_parent_page'] ?? 0 );
            // Since WordPress 6.3 unsynced patterns are stored as wp_block too,
            // so saving one also schedules a (harmless, empty) pass.
            $accept   = $post->post_type === 'wp_block'
                || ( $parent > 0 && (
                    ( $post->post_type === 'page' && (int) $post->post_parent === $parent )
                    || (int) $post->ID === $parent
                ) );
            if ( $accept ) {
                self::schedule_structure_pass( $settings );
            }
        } catch ( \Throwable $e ) {
            self::log_error( 'runner structure trigger failed', $e, ( $post instanceof WP_Post ) ? (int) $post->ID : ( is_numeric( $post ) ? (int) $post : 0 ) );
        }
    }

    /** The structure path's only write: a pass at +STRUCTURE_DELAY, keeping an earlier event. */
    private static function schedule_structure_pass( array $settings ): void {
        if ( AI4D_Topics_Settings::runner_active( $settings ) ) {
            self::schedule( self::STRUCTURE_DELAY );
        }
    }

    /** After any successful send: suggestions are due; a pass is wanted unless one is running here. */
    public function on_sent( $post_id = 0 ): void {
        try {
            AI4D_Topics_Suggestions::mark_all_for_refresh();
            if ( ! self::$in_pass && AI4D_Topics_Settings::runner_active() ) {
                self::schedule( 0 );
            }
        } catch ( \Throwable $e ) {
            self::log_error( 'runner: after a send', $e, (int) $post_id );
        }
    }

    /** Fires on every save, changed or not, so saving the settings always schedules a pass. */
    public function on_settings_pre_update( $value, $old_value = null ) {
        try {
            if ( is_array( $value ) && AI4D_Topics_Settings::runner_active( $value ) ) {
                self::schedule( 0 );
            }
        } catch ( \Throwable $e ) {
            self::log_error( 'runner: settings save', $e );
        } finally {
            return $value;
        }
    }

    public function on_settings_updated( $old_value, $value ): void {
        try {
            $this->settings_saved( is_array( $old_value ) ? $old_value : array(), is_array( $value ) ? $value : array() );
        } catch ( \Throwable $e ) {
            self::log_error( 'runner: settings save', $e );
        }
    }

    public function on_settings_added( $option, $value ): void {
        try {
            $this->settings_saved( array(), is_array( $value ) ? $value : array() );
        } catch ( \Throwable $e ) {
            self::log_error( 'runner: settings save', $e );
        }
    }

    private function settings_saved( array $old, array $new ): void {
        if ( ! AI4D_Topics_Settings::runner_active( $new ) ) {
            self::clear_runner_events();
            return;
        }
        $defaults = ( new AI4D_Topics_Settings() )->defaults();
        $old      = array_merge( $defaults, $old );
        $new      = array_merge( $defaults, $new );
        foreach ( self::SIMILAR_KEYS as $key ) {
            if ( $old[ $key ] != $new[ $key ] ) { // phpcs:ignore Universal.Operators.StrictComparisons -- '' vs null, bool vs '1'
                AI4D_Topics_Suggestions::mark_all_for_refresh();
                break;
            }
        }
        self::ensure_daily();
        self::schedule( 0 );
    }

    public function on_runner_event(): void {
        try {
            $this->run_pass();
        } catch ( \Throwable $e ) {
            self::log_error( 'runner event', $e );
        }
    }

    public function on_daily_event(): void {
        try {
            if ( ! AI4D_Topics_Settings::runner_active() ) {
                self::clear_runner_events();
                return;
            }
            AI4D_Topics_Suggestions::mark_all_for_refresh();
            self::schedule( 0 );
        } catch ( \Throwable $e ) {
            self::log_error( 'runner daily event', $e );
        }
    }

    /** The daily event exists while the runner is active. */
    public function on_init(): void {
        try {
            if ( AI4D_Topics_Settings::runner_active() ) {
                self::ensure_daily();
            }
        } catch ( \Throwable $e ) {
            self::log_error( 'runner: daily event check', $e );
        }
    }

    // ----------------------------------------------------------- scheduling

    /** Drop this request's cached copy of the cron option (decision 9). */
    public static function refresh_cron_cache(): void {
        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_delete( 'cron', 'options' );
    }

    /**
     * Keep exactly one runner event, at the earliest wanted time. Reads the cron
     * row fresh; writes nothing when it already holds an event due by
     * time() + $delay. Returns the timestamp written, or null.
     */
    public static function schedule( int $delay = 0 ): ?int {
        global $wpdb;

        $raw   = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cron'" );
        $fresh = maybe_unserialize( $raw );
        $fresh = is_array( $fresh ) ? $fresh : array();
        $at    = time() + max( 0, $delay );

        foreach ( $fresh as $ts => $hooks ) {
            if ( $ts === 'version' || ! is_array( $hooks ) ) {
                continue;
            }
            if ( isset( $hooks[ self::HOOK ] ) && (int) $ts <= $at ) {
                // Later core cron writes in this request must start from the current array.
                if ( $fresh != get_option( 'cron' ) ) { // phpcs:ignore Universal.Operators.StrictComparisons
                    self::refresh_cron_cache();
                }
                return null;
            }
        }

        self::refresh_cron_cache();
        wp_clear_scheduled_hook( self::HOOK );
        $ok = wp_schedule_single_event( $at, self::HOOK );
        return ( $ok === false || is_wp_error( $ok ) ) ? null : $at;
    }

    /** All three of the plugin's events (deactivation). */
    public static function clear_events(): void {
        self::refresh_cron_cache();
        wp_clear_scheduled_hook( self::HOOK );
        wp_clear_scheduled_hook( self::DAILY_HOOK );
        wp_clear_scheduled_hook( self::TAXONOMY_HOOK );
    }

    /** The runner's two events (switched off); the taxonomy refresh exists with every switch off. */
    private static function clear_runner_events(): void {
        self::refresh_cron_cache();
        wp_clear_scheduled_hook( self::HOOK );
        wp_clear_scheduled_hook( self::DAILY_HOOK );
    }

    private static function ensure_daily(): void {
        if ( wp_next_scheduled( self::DAILY_HOOK ) ) {
            return;
        }
        self::refresh_cron_cache();
        if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
            wp_schedule_event( time(), 'daily', self::DAILY_HOOK );
        }
    }

    // ---------------------------------------------------------------- state

    /** The runner state, read fresh from the database. */
    public static function state(): array {
        wp_cache_delete( self::STATE_OPTION, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        $stored = get_option( self::STATE_OPTION, array() );
        $state  = array_merge( self::default_state(), is_array( $stored ) ? $stored : array() );

        foreach ( array( 'paused_until', 'similar_paused_until', 'similar_level', 'failures', 'systemic_level', 'late_streak', 'error_streak', 'refreshed_at', 'refreshed_count' ) as $key ) {
            $state[ $key ] = (int) $state[ $key ];
        }
        foreach ( array( 'refused_streak', 'last_refused_streak', 'held' ) as $key ) {
            $state[ $key ] = is_array( $state[ $key ] ) ? array_values( array_map( 'intval', $state[ $key ] ) ) : array();
        }
        $state['current'] = is_array( $state['current'] ) ? $state['current'] : null;
        return $state;
    }

    private static function default_state(): array {
        return array(
            'paused_until'         => 0,
            'similar_paused_until' => 0,
            'similar_level'        => 0,
            'failures'             => 0,
            'refused_streak'       => array(),
            'last_refused_streak'  => array(),
            'held'                 => array(),
            'systemic_level'       => 0,
            'late_streak'          => 0,
            'error_streak'         => 0,
            'current'              => null,
            'last_pass'            => null,
            'refreshed_at'         => 0,
            'refreshed_count'      => 0,
        );
    }

    private static function save_state( array $state ): void {
        update_option( self::STATE_OPTION, $state, false );
    }

    /**
     * "Retry failed": clears every refusal and retry time, the pauses and
     * streaks, and schedules a pass. Returns the number of articles cleared.
     */
    public static function retry_failed(): int {
        global $wpdb;

        $count = (int) $wpdb->get_var(
            "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key IN ('_ai4d_failed_hash', '_ai4d_retry')"
        );
        delete_post_meta_by_key( '_ai4d_failed_hash' );
        delete_post_meta_by_key( '_ai4d_retry' );

        $state = self::state();
        foreach ( array( 'paused_until', 'failures', 'systemic_level', 'error_streak', 'late_streak' ) as $key ) {
            $state[ $key ] = 0;
        }
        foreach ( array( 'refused_streak', 'last_refused_streak', 'held' ) as $key ) {
            $state[ $key ] = array();
        }
        self::save_state( $state );

        if ( AI4D_Topics_Settings::runner_active() ) {
            self::schedule( 0 );
        }
        return $count;
    }

    // ----------------------------------------------------------------- scan

    /**
     * Eligible articles of the processed types, by ID, in batches of 200.
     * - out_of_date: due to be sent now (out of date, not waiting on a retry
     *   time and not being sent inline), ID ascending;
     * - retry_waiting: out of date, waiting on their retry time;
     * - waiting_until: the earliest retry time or in-flight end, or null;
     * - similar_due: suggestions due, oldest fetched_at first (missing first);
     * - failed: holding a refusal of their current payload.
     *
     * @return array{eligible: int, out_of_date: int[], waiting_until: ?int, similar_due: int[], failed: int[], retry_waiting: int[]}
     */
    public function scan(): array {
        $scan = $this->collect();
        unset( $scan['order'] );
        return $scan;
    }

    /** scan() plus 'order': every eligible article, oldest suggestions first. */
    private function collect(): array {
        $settings = AI4D_Topics_Settings::get_all();
        $types    = AI4D_Topics_Settings::processed_types( $settings );
        $statuses = array_values( array_filter( (array) $settings['allowed_statuses'], 'is_string' ) );
        $now      = time();

        $out     = array( 'eligible' => 0, 'out_of_date' => array(), 'waiting_until' => null, 'similar_due' => array(), 'failed' => array(), 'retry_waiting' => array() );
        $fetched = array();
        $similar = array();

        for ( $page = 1; $types && $statuses; $page++ ) {
            $ids = array_map( 'intval', get_posts( array(
                'post_type'              => $types,
                'post_status'            => $statuses,
                'posts_per_page'         => self::BATCH,
                'paged'                  => $page,
                'orderby'                => 'ID',
                'order'                  => 'ASC',
                'fields'                 => 'ids',
                'no_found_rows'          => true,
                'suppress_filters'       => true,
                'ignore_sticky_posts'    => true,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
            ) ) );
            if ( $ids && function_exists( '_prime_post_caches' ) ) {
                _prime_post_caches( $ids, true, true );
            }

            foreach ( $ids as $id ) {
                if ( $this->extractor->should_process( $id, false ) !== null ) {
                    continue;
                }
                $out['eligible']++;
                $fetched[ $id ] = AI4D_Topics_Suggestions::fetched_at( $id );
                if ( AI4D_Topics_Suggestions::is_due( $id ) ) {
                    $similar[ $id ] = $fetched[ $id ];
                }

                if ( $this->extractor->is_out_of_date( $id ) ) {
                    $retry_at = self::retry_at( $id );
                    if ( $retry_at > $now ) {
                        $out['retry_waiting'][] = $id;
                        $out['waiting_until']   = self::earliest( $out['waiting_until'], $retry_at );
                    } elseif ( AI4D_Topics_Extractor::is_in_flight( $id ) ) {
                        $out['waiting_until'] = self::earliest( $out['waiting_until'], $now + self::SHORT_WAIT );
                    } else {
                        $out['out_of_date'][] = $id;
                    }
                } elseif ( $this->holds_refusal( $id ) ) {
                    $out['failed'][] = $id;
                }
            }

            if ( count( $ids ) < self::BATCH ) {
                break;
            }
        }

        $out['similar_due'] = self::oldest_first( $similar );
        $out['order']       = self::oldest_first( $fetched );
        return $out;
    }

    private function holds_refusal( int $id ): bool {
        $failed = (string) get_post_meta( $id, '_ai4d_failed_hash', true );
        $post   = $failed !== '' ? get_post( $id ) : null;
        return $post !== null
            && AI4D_Topics_Extractor::payload_hash( $this->extractor->payload( $post ) ) === $failed;
    }

    /** IDs ordered by their value (fetched_at) ascending, then by ID. */
    private static function oldest_first( array $fetched ): array {
        $ids = array_keys( $fetched );
        usort( $ids, function ( $a, $b ) use ( $fetched ) {
            return array( $fetched[ $a ], $a ) <=> array( $fetched[ $b ], $b );
        } );
        return $ids;
    }

    // ----------------------------------------------------------------- pass

    /**
     * One background pass (spec 6.5). Never throws.
     *
     * remaining: articles due but not attempted, plus suggestions due but not
     * attempted when the refresh ran out of time. next_run: the time the pass
     * asked for (null = nothing wanted).
     *
     * @return array{status: string, sent: int, failed: int, skipped: int, refreshed: int, remaining: int, next_run: ?int}
     */
    public function run_pass( ?float $request_start = null ): array {
        $result = array( 'status' => self::ERROR, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'refreshed' => 0, 'remaining' => 0, 'next_run' => null );

        $token       = null;
        $state       = null;
        $fallback_at = null;
        // True while a fallback (ours, or an earlier event) is known to be in place.
        $fallback_in_place = false;

        try {
            $start    = $this->start_time( $request_start );
            $settings = AI4D_Topics_Settings::get_all();

            // Step 1: don't start when sending can't work. Nothing is scheduled.
            if ( ! AI4D_Topics_Settings::runner_active( $settings ) ) {
                $result['status'] = self::INACTIVE;
                return $result;
            }
            if ( ! empty( $settings['dry_run'] ) ) {
                $result['status'] = self::DRY_RUN;
                return $result;
            }
            if ( AI4D_Topics_Settings::connection()['error'] !== null ) {
                $result['status'] = self::NOT_CONFIGURED;
                return $result;
            }

            // Step 2: the run lock.
            $token = AI4D_Topics_Lock::acquire();
            if ( $token === null ) {
                $result['status']   = self::BUSY;
                $result['next_run'] = time() + self::SHORT_WAIT;
                self::schedule( self::SHORT_WAIT );
                return $result;
            }
            self::$in_pass = true;

            // Fresh after the lock: a stale copy must not overwrite the counters.
            $state = self::state();
            $this->handle_crash_marker( $state );

            // Fallback: left in place if PHP dies before the end step.
            $fallback_at       = self::schedule( self::step( $state['error_streak'] ) );
            $fallback_in_place = true;

            $wanted = $this->work( $state, $start, $result );

            $state['error_streak'] = 0;
            $state['current']      = null;
            $state['last_pass']    = self::last_pass( $result );
            if ( $result['refreshed'] > 0 ) {
                $state['refreshed_at']    = time();
                $state['refreshed_count'] = $result['refreshed'];
            }
            self::save_state( $state );
            self::log_summary( $result );

            // End step (decision 14).
            $fallback_in_place = false;
            self::refresh_cron_cache();
            $crons = _get_cron_array(); // fresh after refresh_cron_cache(); wp_get_scheduled_event() is WP 5.1+
            if ( $fallback_at !== null && is_array( $crons ) && isset( $crons[ $fallback_at ][ self::HOOK ] ) ) {
                wp_unschedule_event( $fallback_at, self::HOOK );
            }
            if ( $wanted !== null ) {
                self::schedule( max( 0, $wanted - time() ) );
            }
            $result['next_run'] = $wanted;
        } catch ( \Throwable $e ) {
            $result['status']   = self::ERROR;
            $result['next_run'] = null;
            $this->record_error( $e, $token !== null, $state, $result, ! $fallback_in_place );
        } finally {
            if ( $token !== null ) {
                try {
                    AI4D_Topics_Lock::release( $token );
                } catch ( \Throwable $e ) {
                    error_log( 'ai4d-topics: could not release the run lock: ' . $e->getMessage() );
                }
            }
            self::$in_pass = false;
            self::refresh_cron_cache();
        }
        return $result;
    }

    /**
     * Steps 2 (pauses) to 6 (next run) under the lock. Sets $result's status and
     * counts; returns the wanted next run (timestamp) or null.
     */
    private function work( array &$state, float $start, array &$result ): ?int {
        $now = time();

        // Paused, or the toolkit marked unavailable: wait for the later end.
        $pause_end = max( $state['paused_until'], AI4D_Topics_Extractor::toolkit_down_until() );
        if ( $pause_end > $now ) {
            $state['late_streak'] = 0;
            $result['status']     = self::PAUSED;
            return $pause_end;
        }

        // Step 3: the out-of-date set (consultations worked out once per pass).
        AI4D_Topics_Consultations::reset();
        $scan           = $this->collect();
        $due            = $scan['out_of_date'];
        $waiting        = $scan['waiting_until'];
        $similar_paused = $state['similar_paused_until'] > $now;
        $similar_due    = $similar_paused ? array() : $scan['similar_due'];
        if ( $similar_paused && $scan['similar_due'] ) {
            $waiting = self::earliest( $waiting, $state['similar_paused_until'] );
        }

        if ( ! $due && ! $similar_due ) {
            $state['late_streak'] = 0;
            $result['status']     = self::DONE;
            return $waiting === null ? null : max( $waiting, time() + self::SHORT_WAIT );
        }

        // Decision 18: late when the first due call can't start within the time limit.
        $extract_timeout = $this->extract_timeout();
        $settings        = AI4D_Topics_Settings::get_all();
        $forced          = false;
        if ( ! $this->fits( $start, $due ? $extract_timeout : $this->similar_timeout( $settings ) ) ) {
            $state['late_streak']++;
            if ( $state['late_streak'] < self::LATE_FORCE_AT ) {
                $result['status']    = self::LATE;
                $result['remaining'] = count( $due ) + count( $similar_due );
                return time() + self::SHORT_WAIT;
            }
            $forced = true; // the third late pass in a row makes exactly one call
        } else {
            $state['late_streak'] = 0;
        }

        $calls       = 0;
        $last_failed = false;
        $stop        = null; // 'time' or 'pause'
        $left        = 0;

        // Step 4: send, one at a time, ID ascending.
        foreach ( $due as $i => $id ) {
            if ( $forced ? $calls >= 1 : ! $this->fits( $start, $extract_timeout ) ) {
                $stop = 'time';
                $left = count( $due ) - $i;
                break;
            }
            if ( AI4D_Topics_Extractor::is_in_flight( $id ) ) {
                $waiting = self::earliest( $waiting, time() + self::SHORT_WAIT );
                continue;
            }

            $state['current'] = array( 'id' => $id, 'at' => time(), 'kind' => 'extract' );
            self::save_state( $state );
            $outcome          = $this->extractor->run( $id, 'runner' );
            $state['current'] = null;
            $calls++;
            $last_failed = false;

            switch ( $outcome ) {
                case AI4D_Topics_Extractor::OUTCOME_SENT:
                    $result['sent']++;
                    $state['failures']            = 0;
                    $state['refused_streak']      = array();
                    $state['systemic_level']      = 0;
                    $state['held']                = array();
                    $state['last_refused_streak'] = array();
                    break;
                case AI4D_Topics_Extractor::OUTCOME_FAILED_REFUSED:
                    $result['failed']++;
                    $last_failed = true;
                    if ( $this->on_refused( $id, $state ) ) {
                        $stop = 'pause';
                    }
                    break;
                case AI4D_Topics_Extractor::OUTCOME_FAILED_UNAVAILABLE:
                    // Decision 6: the unavailable mark ends the pass; the rest go next time.
                    $result['failed']++;
                    $last_failed = true;
                    self::add_retry( $id, '_ai4d_retry' );
                    $this->count_failure( $state );
                    $stop = 'pause';
                    break;
                case AI4D_Topics_Extractor::OUTCOME_PLUGIN_ERROR:
                    // Decision 7: a retry time and a failure, no unavailable mark; go on.
                    $result['failed']++;
                    $last_failed = true;
                    $waiting     = self::earliest( $waiting, self::add_retry( $id, '_ai4d_retry' ) );
                    if ( $this->count_failure( $state ) ) {
                        $stop = 'pause';
                    }
                    break;
                default:
                    // skipped (re-checked by should_process() in run()); duplicate,
                    // toolkit_unavailable and dry_run do not occur for the runner.
                    $result['skipped']++;
            }
            self::save_state( $state );

            if ( $stop !== null ) {
                $left = count( $due ) - $i - 1;
                break;
            }
        }

        if ( $stop === 'pause' ) {
            $result['status']    = self::PAUSED;
            $result['remaining'] = $left;
            // After an unavailable failure: the mark's end (decision 14).
            $end = max( $state['paused_until'], AI4D_Topics_Extractor::toolkit_down_until() );
            return max( $end, time() + self::SHORT_WAIT );
        }

        // Step 5: suggestions, only once no article is due now (decision 7).
        $similar_left = 0;
        $resent       = 0;
        if ( $stop === null && ! $similar_paused ) {
            foreach ( $scan['order'] as $id ) {
                if ( ! AI4D_Topics_Suggestions::is_due( $id ) ) {
                    continue;
                }
                if ( $forced ? $calls >= 1 : ! $this->fits( $start, $this->similar_timeout( $settings ) ) ) {
                    $similar_left = $this->count_similar_due( $scan['order'] );
                    break;
                }

                $state['current'] = array( 'id' => $id, 'at' => time(), 'kind' => 'similar' );
                self::save_state( $state );
                $error = null;
                try {
                    $outcome = $this->suggestions->refresh( $id );
                } catch ( \Throwable $e ) {
                    // refresh() has no catch-all: a throw is this article's failure,
                    // not the pass's (spec 6.0 point 2), with its own retry.
                    $outcome = AI4D_Topics_Suggestions::FAILED;
                    $error   = $e;
                    self::add_retry( $id, '_ai4d_similar_retry' );
                }
                $state['current'] = null;
                $calls++;

                if ( $outcome === AI4D_Topics_Suggestions::FAILED ) {
                    // Ends this pass's refreshes; never a runner failure (spec 6.6).
                    $last_failed = true;
                    $this->pause_suggestions( $id, $state, $error );
                    self::save_state( $state );
                    if ( $this->count_similar_due( $scan['order'] ) > 0 ) {
                        $waiting = self::earliest( $waiting, $state['similar_paused_until'] );
                    }
                    break;
                }
                $last_failed = false;
                $result['refreshed']++;
                $state['similar_level'] = 0;
                if ( $outcome === AI4D_Topics_Suggestions::RESEND_404 ) {
                    $resent++; // now out of date: the next pass re-sends it
                }
                self::save_state( $state );
            }
        }

        // Step 6: the next run.
        $now = time();
        if ( $stop === 'time' || $similar_left > 0 ) {
            if ( $calls === 0 ) {
                // Due work, yet no call could start for a reason other than lateness.
                $result['status']    = self::NO_PROGRESS;
                $result['remaining'] = $left + $similar_left;
                AI4D_Topics_Log::append( 'warning', 0, 'runner_no_progress: work is due but no call could start; next pass in 15 min' );
                return $now + self::NO_PROGRESS_WAIT;
            }
            $result['status']    = self::MORE;
            $result['remaining'] = $left + $similar_left;
            return $last_failed ? $now + self::SHORT_WAIT : $now;
        }
        if ( $resent > 0 ) {
            $result['status']    = self::MORE;
            $result['remaining'] = $resent;
            return $last_failed ? $now + self::SHORT_WAIT : $now;
        }

        $result['status'] = self::DONE;
        return $waiting === null ? null : max( $waiting, $now + self::SHORT_WAIT );
    }

    /**
     * Decision 19. Returns true when the pass must end (a possible systemic refusal).
     */
    private function on_refused( int $id, array &$state ): bool {
        $state['refused_streak'][] = $id;
        if ( count( $state['refused_streak'] ) < self::STREAK_LENGTH ) {
            return false;
        }

        $set = array_values( array_unique( array_map( 'intval', $state['refused_streak'] ) ) );
        sort( $set );
        $last = array_map( 'intval', $state['last_refused_streak'] );
        sort( $last );
        $state['refused_streak'] = array();

        if ( $set === $last ) {
            // Refused individually: keep their refusals and go on.
            $state['held'] = $set;
            AI4D_Topics_Log::append( 'warning', 0, sprintf( 'runner: articles %s refused individually; kept as refused', implode( ', ', $set ) ) );
            return false;
        }

        // A possible systemic refusal: clear the streak's and the held refusals, pause.
        foreach ( array_unique( array_merge( $set, $state['held'] ) ) as $pid ) {
            delete_post_meta( (int) $pid, '_ai4d_failed_hash' );
        }
        $pause                        = self::step( $state['systemic_level'] );
        $state['held']                = array();
        $state['last_refused_streak'] = $set;
        $state['paused_until']        = max( $state['paused_until'], time() + $pause );
        $state['systemic_level']++;
        AI4D_Topics_Log::append( 'warning', 0, sprintf(
            'runner: %d articles refused in a row (%s), possible systemic refusal; their refusals cleared, paused %d min',
            count( $set ),
            implode( ', ', $set ),
            (int) ( $pause / 60 )
        ) );
        return true;
    }

    /** One more failure; at 3 or more, pause 15 min. Returns true when paused. */
    private function count_failure( array &$state ): bool {
        $state['failures']++;
        if ( $state['failures'] < self::MAX_FAILURES ) {
            return false;
        }
        $state['paused_until'] = max( $state['paused_until'], time() + self::FAILURE_PAUSE );
        if ( $state['failures'] === self::MAX_FAILURES ) {
            AI4D_Topics_Log::append( 'warning', 0, sprintf( 'runner: %d failures in a row, paused 15 min', $state['failures'] ) );
        }
        return true;
    }

    /** Decisions 7 and 20: escalating suggestions pause, one log row per pause. */
    private function pause_suggestions( int $id, array &$state, ?\Throwable $error = null ): void {
        $pause                         = self::step( $state['similar_level'] );
        $state['similar_paused_until'] = time() + $pause;
        $state['similar_level']++;
        AI4D_Topics_Log::append( 'warning', $id, sprintf(
            'similar-articles call failed%s; suggestions paused %d min',
            $error ? ' (' . self::describe( $error ) . ')' : '',
            (int) ( $pause / 60 )
        ) );
    }

    /**
     * A pass that finds `current` set: that call killed PHP. Give the article its
     * next retry (extract or suggestions), log it once, raise the error streak.
     */
    private function handle_crash_marker( array &$state ): void {
        $current = $state['current'];
        if ( ! is_array( $current ) || empty( $current['id'] ) ) {
            $state['current'] = null;
            return;
        }
        $id = (int) $current['id'];
        self::add_retry( $id, ( $current['kind'] ?? 'extract' ) === 'similar' ? '_ai4d_similar_retry' : '_ai4d_retry' );
        AI4D_Topics_Log::append( 'failure', $id, sprintf( 'runner_crashed (article %d)', $id ) );
        $state['error_streak']++;
        $state['current'] = null;
        self::save_state( $state );
    }

    /** Status error: keep the fallback, raise the error streak, one log row. Never throws. */
    private function record_error( \Throwable $e, bool $locked, ?array $state, array $result, bool $need_fallback ): void {
        try {
            $streak = 0;
            if ( $locked ) {
                $state                 = $state ?? self::state();
                $state['error_streak'] = (int) $state['error_streak'] + 1;
                $state['current']      = null;
                $state['last_pass']    = self::last_pass( $result );
                self::save_state( $state );
                $streak = $state['error_streak'];
                if ( $need_fallback ) {
                    self::schedule( self::step( $streak - 1 ) );
                }
            }
            AI4D_Topics_Log::append( 'runner_error', 0, sprintf( 'runner pass failed (%d in a row): %s', $streak, self::describe( $e ) ) );
        } catch ( \Throwable $inner ) {
            error_log( 'ai4d-topics: runner pass failed: ' . $e->getMessage() . '; recording it failed: ' . $inner->getMessage() );
        }
    }

    // -------------------------------------------------------------- helpers

    private function start_time( ?float $request_start ): float {
        if ( $request_start !== null ) {
            return $request_start;
        }
        if ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) && is_numeric( $_SERVER['REQUEST_TIME_FLOAT'] ) ) {
            return (float) $_SERVER['REQUEST_TIME_FLOAT'];
        }
        return $this->now();
    }

    private function now(): float {
        return (float) call_user_func( $this->clock );
    }

    /** Time to reserve for one article's suggestion refresh: two requests with the same-consultation switch on. */
    private function similar_timeout( array $settings ): int {
        return AI4D_Topics_API_Client::TIMEOUT_SIMILAR * ( ! empty( $settings['similar_same_show'] ) ? 2 : 1 );
    }

    /** The 45 s rule: elapsed since the request began + the call's timeout. */
    private function fits( float $start, int $timeout ): bool {
        return ( $this->now() - $start ) + $timeout <= self::TIME_LIMIT;
    }

    private function extract_timeout(): int {
        return AI4D_Topics_Settings::connection()['mode'] === 'gateway'
            ? AI4D_Topics_API_Client::TIMEOUT_EXTRACT_GATEWAY
            : AI4D_Topics_API_Client::TIMEOUT_EXTRACT;
    }

    private function count_similar_due( array $order ): int {
        $n = 0;
        foreach ( $order as $id ) {
            if ( AI4D_Topics_Suggestions::is_due( $id ) ) {
                $n++;
            }
        }
        return $n;
    }

    private static function step( int $level ): int {
        return self::PAUSE_STEPS[ min( max( 0, $level ), count( self::PAUSE_STEPS ) - 1 ) ];
    }

    private static function earliest( ?int $a, int $b ): int {
        return $a === null ? $b : min( $a, $b );
    }

    private static function retry_at( int $id ): int {
        $retry = json_decode( (string) get_post_meta( $id, '_ai4d_retry', true ), true );
        return is_array( $retry ) ? (int) ( $retry['next_at'] ?? 0 ) : 0;
    }

    /** The next attempt in $key ({attempts, next_at}, delays 5 min, 30 min, 2 h, daily). Returns next_at. */
    private static function add_retry( int $id, string $key ): int {
        $old      = json_decode( (string) get_post_meta( $id, $key, true ), true );
        $attempts = is_array( $old ) ? (int) ( $old['attempts'] ?? 0 ) + 1 : 1;
        $delays   = AI4D_Topics_Suggestions::RETRY_DELAYS;
        $next_at  = time() + $delays[ min( $attempts, count( $delays ) ) - 1 ];
        update_post_meta( $id, $key, wp_slash( wp_json_encode( array( 'attempts' => $attempts, 'next_at' => $next_at ) ) ) );
        return $next_at;
    }

    private static function last_pass( array $result ): array {
        return array(
            'at'        => time(),
            'status'    => $result['status'],
            'sent'      => $result['sent'],
            'failed'    => $result['failed'],
            'skipped'   => $result['skipped'],
            'refreshed' => $result['refreshed'],
        );
    }

    /** One row per pass, only when it sent, failed or refreshed something (decision 20). */
    private static function log_summary( array $result ): void {
        if ( $result['sent'] + $result['failed'] + $result['refreshed'] === 0 ) {
            return;
        }
        AI4D_Topics_Log::append( 'runner', 0, sprintf(
            'sent %d, failed %d, skipped %d, suggestions %d',
            $result['sent'],
            $result['failed'],
            $result['skipped'],
            $result['refreshed']
        ) );
    }

    private static function log_error( string $what, \Throwable $e, int $post_id = 0 ): void {
        try {
            AI4D_Topics_Log::append( 'runner_error', $post_id, $what . ': ' . self::describe( $e ) );
        } catch ( \Throwable $inner ) {
            error_log( 'ai4d-topics: ' . $what . ': ' . $e->getMessage() );
        }
    }

    /** A short, single-line description for the log. */
    private static function describe( \Throwable $e ): string {
        $text = get_class( $e ) . ': ' . preg_replace( '/\s+/', ' ', (string) $e->getMessage() );
        return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 200, 'UTF-8' ) : substr( $text, 0, 200 );
    }
}
