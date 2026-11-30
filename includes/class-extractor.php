<?php
/**
 * Extractor — the one send path (spec 6.0, 6.2, 6.4).
 *
 * Single home of eligibility (should_process()), the payload and its hash,
 * "out of date", and run(), which every path uses: the publish hook (save),
 * Re-extract (manual), the Bulk page (bulk) and the background runner (runner).
 *
 * On failure the post keeps its last known good topics and gets the error in
 * _ai4d_extraction_error plus a log row. Nothing here writes to a post itself:
 * only post meta, transients and the log.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AI4D_Topics_Extractor {

    /**
     * Every post-meta key this plugin writes. uninstall-cleanup.php removes
     * them all in the remove_everything mode.
     */
    const POST_META_KEYS = array(
        '_ai4d_topics',
        '_ai4d_extracted_at',
        '_ai4d_taxonomy_version',
        '_ai4d_extraction_error',
        '_ai4d_group',
        '_ai4d_sent_hash',
        '_ai4d_failed_hash',
        '_ai4d_similar',
        '_ai4d_resent_404_hash',
        '_ai4d_retry',
        '_ai4d_similar_retry',
    );

    /** The topic keys (v0.1.12's four): what the metabox's "Clear topics" deletes. */
    const TOPIC_META_KEYS = array(
        '_ai4d_topics',
        '_ai4d_extracted_at',
        '_ai4d_taxonomy_version',
        '_ai4d_extraction_error',
    );

    // run() outcomes (decision 5).
    const OUTCOME_SENT                = 'sent';
    const OUTCOME_SKIPPED             = 'skipped';
    const OUTCOME_DRY_RUN             = 'dry_run';
    const OUTCOME_DUPLICATE           = 'duplicate';
    const OUTCOME_TOOLKIT_UNAVAILABLE = 'toolkit_unavailable';
    const OUTCOME_FAILED_UNAVAILABLE  = 'failed_unavailable';
    const OUTCOME_FAILED_REFUSED      = 'failed_refused';
    const OUTCOME_PLUGIN_ERROR        = 'plugin_error';

    // "Toolkit unavailable" mark (spec 6.0 point 10): value = until-timestamp.
    const DOWN_TRANSIENT = 'ai4d_topics_toolkit_down';
    const DOWN_SECONDS   = 300;
    // In-flight marker per article, set for the duration of the extract call.
    const INFLIGHT_PREFIX  = 'ai4d_topics_inflight_';
    const INFLIGHT_SECONDS = 60;
    // Duplicate-send skip window (spec 6.0 point 9).
    const DUPLICATE_SECONDS = 60;
    const TITLE_MAX_CHARS   = 1000;
    // Client errors raised before any request: never a sign the toolkit is down.
    const CONFIG_ERRORS = array( 'backend_url_not_configured', 'gateway_not_configured' );

    private $api_client;

    public function __construct( ?AI4D_Topics_API_Client $api_client = null ) {
        $this->api_client = $api_client ?: new AI4D_Topics_API_Client();
    }

    /**
     * Eligibility gate. Returns null when the post is eligible, otherwise a short
     * reason code naming the check that rejected it (shown in the log and metabox).
     *
     * Lists and counts pass $check_connection = false (decision 22): the
     * connection check belongs where sending happens.
     *
     * empty_body and title_skipped apply only while the runner is active, so
     * inline saves behave as in v0.1.12 until a 0.2.0 switch is on (spec 6.2).
     */
    public function should_process( int $post_id, bool $check_connection = true ): ?string {
        $settings = AI4D_Topics_Settings::get_all();

        // The active mode's URL (and key, via the gateway) must be set:
        // backend_url_not_configured or gateway_not_configured.
        if ( $check_connection ) {
            $conn = AI4D_Topics_Settings::connection();
            if ( $conn['error'] !== null ) {
                return $conn['error'];
            }
        }

        $post = get_post( $post_id );
        if ( ! $post ) {
            return 'post_not_found';
        }

        // The inline type, or a background type that is registered right now.
        if ( ! in_array( $post->post_type, AI4D_Topics_Settings::processed_types( $settings ), true ) ) {
            return 'post_type_mismatch';
        }

        if ( ! in_array( $post->post_status, (array) $settings['allowed_statuses'], true ) ) {
            return 'post_status_not_allowed';
        }

        if ( ! empty( $settings['allowed_authors'] )
             && ! in_array( (int) $post->post_author, $settings['allowed_authors'], true ) ) {
            return 'author_not_allowed';
        }

        $tag_slugs = wp_list_pluck( wp_get_post_tags( $post_id ), 'slug' );
        $tag_slugs = array_map( 'strtolower', $tag_slugs );

        // Exclude tags take precedence.
        if ( ! empty( array_intersect( $tag_slugs, (array) $settings['exclude_tags'] ) ) ) {
            return 'excluded_tag_matched';
        }

        // If include_tag is set, the post must have it.
        if ( $settings['include_tag'] !== '' && ! in_array( $settings['include_tag'], $tag_slugs, true ) ) {
            return 'include_tag_missing';
        }

        if ( AI4D_Topics_Settings::runner_active( $settings ) ) {
            if ( self::article_text( $post ) === '' ) {
                return 'empty_body';
            }
            if ( AI4D_Topics_Settings::is_skip_title( (string) $post->post_title, $settings ) ) {
                return 'title_skipped';
            }
        }

        return null;
    }

    /** The article body as sent: shortcodes and tags stripped, trimmed. */
    public static function article_text( WP_Post $post ): string {
        return trim( wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) ) );
    }

    /** The title as sent: tags stripped, entities decoded, trimmed, cut to 1,000 characters. */
    private static function title_text( WP_Post $post ): string {
        $title = trim( html_entity_decode( wp_strip_all_tags( (string) $post->post_title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        if ( function_exists( 'mb_substr' ) ) {
            return mb_substr( $title, 0, self::TITLE_MAX_CHARS, 'UTF-8' );
        }
        return substr( $title, 0, self::TITLE_MAX_CHARS );
    }

    /**
     * What would be sent for this post now: 'article', plus 'title' and 'group'
     * only when their switch is on and the value is non-empty. With every switch
     * off it is article only, and no consultation query runs (decision 21).
     */
    public function payload( WP_Post $post ): array {
        $settings = AI4D_Topics_Settings::get_all();
        $payload  = array( 'article' => self::article_text( $post ) );

        if ( ! empty( $settings['send_titles'] ) ) {
            $title = self::title_text( $post );
            if ( $title !== '' ) {
                $payload['title'] = $title;
            }
        }
        if ( ! empty( $settings['send_groups'] ) ) {
            $group = AI4D_Topics_Consultations::group_for( $post );
            if ( $group !== null && $group !== '' ) {
                $payload['group'] = $group;
            }
        }
        return $payload;
    }

    /** SHA-256 of the canonical JSON of the sent fields plus 'language' (keys sorted). */
    public static function payload_hash( array $payload ): string {
        $fields = $payload + array( 'language' => 'el' );
        ksort( $fields );
        return hash( 'sha256', (string) wp_json_encode( $fields ) );
    }

    /**
     * Spec 6.4: eligible, and the hash of what would be sent now differs from
     * both the last sent hash and the last refused hash (missing = different).
     */
    public function is_out_of_date( int $post_id ): bool {
        if ( $this->should_process( $post_id, false ) !== null ) {
            return false;
        }
        $post = get_post( $post_id );
        if ( ! $post ) {
            return false;
        }
        $hash = self::payload_hash( $this->payload( $post ) );
        return $hash !== (string) get_post_meta( $post_id, '_ai4d_sent_hash', true )
            && $hash !== (string) get_post_meta( $post_id, '_ai4d_failed_hash', true );
    }

    public static function toolkit_down_until(): int {
        $until = get_transient( self::DOWN_TRANSIENT );
        return is_numeric( $until ) ? (int) $until : 0;
    }

    public static function toolkit_down(): bool {
        return self::toolkit_down_until() > time();
    }

    public static function mark_toolkit_down(): void {
        set_transient( self::DOWN_TRANSIENT, time() + self::DOWN_SECONDS, self::DOWN_SECONDS );
    }

    public static function clear_toolkit_down(): void {
        delete_transient( self::DOWN_TRANSIENT );
    }

    public static function is_in_flight( int $post_id ): bool {
        return (bool) get_transient( self::INFLIGHT_PREFIX . $post_id );
    }

    /**
     * Send one article. $source: 'save' (the publish hook), 'manual' (Re-extract),
     * 'bulk' (Bulk page) or 'runner' (background pass). Returns an OUTCOME_*
     * value and never throws: an error is recorded as plugin_error.
     */
    public function run( int $post_id, string $source = 'save' ): string {
        try {
            return $this->send( $post_id, $source );
        } catch ( \Throwable $e ) {
            self::record_plugin_error( $post_id, $e );
            return self::OUTCOME_PLUGIN_ERROR;
        }
    }

    private function send( int $post_id, string $source ): string {
        $runner = $source === 'runner';
        $save   = $source === 'save';

        $skip_reason = $this->should_process( $post_id );
        if ( $skip_reason !== null ) {
            // Surface the reason where admins look: the metabox reads the meta,
            // the log row lets them audit silent rejections (not for the runner).
            update_post_meta( $post_id, '_ai4d_extraction_error', 'skipped: ' . $skip_reason );
            if ( ! $runner ) {
                AI4D_Topics_Log::append( 'skipped', $post_id, $skip_reason );
            }
            return self::OUTCOME_SKIPPED;
        }

        $settings = AI4D_Topics_Settings::get_all();
        $post     = get_post( $post_id );
        // Defensive: the post could be deleted between should_process() and here.
        if ( ! $post ) {
            return self::OUTCOME_SKIPPED;
        }

        if ( $settings['dry_run'] ) {
            AI4D_Topics_Log::append( 'dry_run', $post_id, 'matched config but dry_run is enabled — no API call' );
            return self::OUTCOME_DRY_RUN;
        }

        // Consultation members are worked out once per send; the runner resets
        // once per pass instead (spec 6.3).
        if ( ! $runner && ! empty( $settings['send_groups'] ) ) {
            AI4D_Topics_Consultations::reset();
        }
        // Built once: the hash stored after the call is that of what was sent.
        $payload = $this->payload( $post );
        $hash    = self::payload_hash( $payload );

        // A second save within a minute with the same payload (block editor's
        // metabox save, repeated Update clicks) is not sent again. Logs nothing.
        if ( $save
            && $hash === (string) get_post_meta( $post_id, '_ai4d_sent_hash', true )
            && time() - (int) get_post_meta( $post_id, '_ai4d_extracted_at', true ) < self::DUPLICATE_SECONDS ) {
            return self::OUTCOME_DUPLICATE;
        }

        // After the duplicate check: a current article is not reported as failed.
        // While the toolkit is marked unavailable, saves don't wait on it again
        // (spec 6.0 point 10). Re-extract, bulk and the runner decide for themselves.
        if ( $save && self::toolkit_down() ) {
            update_post_meta( $post_id, '_ai4d_extraction_error', self::OUTCOME_TOOLKIT_UNAVAILABLE );
            AI4D_Topics_Log::append( 'failure', $post_id, 'not sent: toolkit marked unavailable after a failed call' );
            return self::OUTCOME_TOOLKIT_UNAVAILABLE;
        }

        $extra = array_intersect_key( $payload, array( 'title' => true, 'group' => true ) );
        set_transient( self::INFLIGHT_PREFIX . $post_id, time(), self::INFLIGHT_SECONDS );
        try {
            $result = $this->api_client->extract( $post_id, $payload['article'], $extra );
        } finally {
            delete_transient( self::INFLIGHT_PREFIX . $post_id );
        }

        // Last-known-good policy: on failure set the error meta, keep _ai4d_topics.
        if ( $result['error'] !== null ) {
            $error = (string) $result['error'];
            update_post_meta( $post_id, '_ai4d_extraction_error', $error );
            AI4D_Topics_Log::append( 'failure', $post_id, 'extraction failed: ' . $error );

            if ( ( $result['error_class'] ?? null ) === AI4D_Topics_API_Client::CLASS_REFUSED ) {
                // Not sent again until the payload changes (decision 16).
                update_post_meta( $post_id, '_ai4d_failed_hash', $hash );
                delete_post_meta( $post_id, '_ai4d_retry' );
                return self::OUTCOME_FAILED_REFUSED;
            }
            // A result without error_class (an older mock) counts as unavailable.
            if ( ! in_array( $error, self::CONFIG_ERRORS, true ) ) {
                self::mark_toolkit_down();
            }
            return self::OUTCOME_FAILED_UNAVAILABLE;
        }

        self::clear_toolkit_down();

        // wp_slash neutralizes WP's automatic wp_unslash() on meta writes. Without it,
        // JSON escape sequences (e.g. Δ for Greek Δ) get stripped — the stored
        // value becomes the literal string "u0394", and json_decode reads it back as
        // plain text instead of the intended character.
        update_post_meta( $post_id, '_ai4d_topics', wp_slash( wp_json_encode( $result['topics'] ) ) );
        update_post_meta( $post_id, '_ai4d_extracted_at', time() );
        if ( $result['taxonomy_version'] ) {
            update_post_meta( $post_id, '_ai4d_taxonomy_version', $result['taxonomy_version'] );
        }
        delete_post_meta( $post_id, '_ai4d_extraction_error' );
        if ( isset( $payload['group'] ) ) {
            update_post_meta( $post_id, '_ai4d_group', $payload['group'] );
        } else {
            delete_post_meta( $post_id, '_ai4d_group' );
        }
        update_post_meta( $post_id, '_ai4d_sent_hash', $hash );
        delete_post_meta( $post_id, '_ai4d_failed_hash' );
        delete_post_meta( $post_id, '_ai4d_retry' );

        if ( ! $runner ) {
            AI4D_Topics_Log::append(
                'success',
                $post_id,
                sprintf( 'extracted %d topics (taxonomy %s)', count( $result['topics'] ), $result['taxonomy_version'] ?? 'n/a' )
            );
        }

        // Side effects of a success: each one only logs if it fails, so it can
        // never turn this extract into plugin_error (decision 5).
        try {
            // Warm the taxonomy cache in the background so synthesized parent
            // slugs resolve to localized labels. A save never fetches it.
            if ( ! get_transient( AI4D_Topics_Renderer::TRANSIENT_KEY ) ) {
                AI4D_Topics_Renderer::schedule_taxonomy_refresh();
                // schedule_taxonomy_refresh() swallows its own errors; check the result.
                if ( ! wp_next_scheduled( 'ai4d_topics_taxonomy_refresh' ) ) {
                    AI4D_Topics_Log::append( 'warning', $post_id, 'taxonomy refresh could not be scheduled' );
                }
            }
        } catch ( \Throwable $e ) {
            self::log_side_effect_error( $post_id, 'taxonomy refresh scheduling', $e );
        }
        try {
            do_action( 'ai4d_topics_sent', $post_id );
        } catch ( \Throwable $e ) {
            self::log_side_effect_error( $post_id, 'ai4d_topics_sent listener', $e );
        }

        return self::OUTCOME_SENT;
    }

    public function on_transition_post_status( $new_status, $old_status, $post ): void {
        try {
            if ( $new_status !== 'publish' ) {
                return;
            }
            if ( ! ( $post instanceof WP_Post ) ) {
                return;
            }
            // Fast-path: only the inline type is extracted on save. The publish hook
            // fires for every post type (pages, CPTs, attachments, background types);
            // logging a skip for each would exhaust the 200-row log with noise.
            if ( $post->post_type !== AI4D_Topics_Settings::get( 'post_type' ) ) {
                return;
            }
            $this->run( (int) $post->ID, 'save' );
        } catch ( \Throwable $e ) {
            // Never block publishing (spec 6.0 point 1).
            self::record_plugin_error( ( $post instanceof WP_Post ) ? (int) $post->ID : 0, $e );
        }
    }

    /** plugin_error in the error meta (topics kept) and a failure log row. Never throws. */
    private static function record_plugin_error( int $post_id, \Throwable $e ): void {
        try {
            if ( $post_id > 0 ) {
                update_post_meta( $post_id, '_ai4d_extraction_error', self::OUTCOME_PLUGIN_ERROR );
            }
            AI4D_Topics_Log::append( 'failure', $post_id, 'plugin error: ' . self::describe( $e ) );
        } catch ( \Throwable $inner ) {
            error_log( 'ai4d-topics: could not record a plugin error: ' . $inner->getMessage() );
        }
    }

    private static function log_side_effect_error( int $post_id, string $what, \Throwable $e ): void {
        try {
            AI4D_Topics_Log::append( 'warning', $post_id, 'after a successful extract, ' . $what . ' failed: ' . self::describe( $e ) );
        } catch ( \Throwable $inner ) {
            error_log( 'ai4d-topics: ' . $what . ' failed: ' . $e->getMessage() );
        }
    }

    /** A short, single-line description for the log (the log is capped, keep rows small). */
    private static function describe( \Throwable $e ): string {
        $text = get_class( $e ) . ': ' . preg_replace( '/\s+/', ' ', (string) $e->getMessage() );
        return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 200, 'UTF-8' ) : substr( $text, 0, 200 );
    }
}
