<?php
/** An extractor whose run() answers from a script (outcomes the runner never sees from the real send path). */
class AI4D_Test_Scripted_Extractor extends AI4D_Topics_Extractor {
    public $outcomes = array();
    public $ran      = array();

    public function run( int $post_id, string $source = 'save' ): string {
        $this->ran[] = $post_id;
        return $this->outcomes[ $post_id ] ?? self::OUTCOME_SENT;
    }
}

class Test_Runner extends AI4D_Topics_Test_Case {

    /** @var float the fake clock (elapsed time for the 45 s rule only) */
    private $now;
    /** @var float seconds the clock jumps per extract call */
    private $tick = 0.0;
    private $saved_request_time;
    private $gateway = false;
    /** @var array[] every HTTP call: array( kind, article id ) */
    private $calls = array();
    /** @var callable( int $id ) */
    private $extract_answer;
    /** @var callable( int $id ) */
    private $similar_answer;
    /** @var array values recorded inside stubs */
    private $seen = array();

    public function setUp(): void {
        parent::setUp();
        register_post_type( 'ogd_article', array( 'public' => true ) );

        $this->now                = (float) time();
        $this->saved_request_time = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        $_SERVER['REQUEST_TIME_FLOAT'] = $this->now;

        $this->settings();
        delete_option( 'ai4d_topics_similar_refresh_at' );

        $this->extract_answer = function () {
            return $this->ok();
        };
        $this->similar_answer = function () {
            return $this->similar_ok();
        };
        add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
            return $this->http( $args, (string) $url );
        }, 10, 3 );

        $this->clear_runner();
        AI4D_Topics_Log::clear();
    }

    public function tearDown(): void {
        if ( $this->saved_request_time === null ) {
            unset( $_SERVER['REQUEST_TIME_FLOAT'] );
        } else {
            $_SERVER['REQUEST_TIME_FLOAT'] = $this->saved_request_time;
        }
        unregister_post_type( 'ogd_article' );
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    /** Replace the settings: direct mode, configured, runner active through ogd_article. */
    private function settings( array $extra = array() ): void {
        update_option( 'ai4d_topics_settings', array_merge( array(
            'connection_mode'       => 'direct',
            'backend_url'           => 'https://api.example.com',
            'post_type'             => 'post',
            'include_tag'           => '',
            'exclude_tags'          => array(),
            'allowed_statuses'      => array( 'publish' ),
            'allowed_authors'       => array(),
            'dry_run'               => false,
            'background_post_types' => array( 'ogd_article' ),
        ), $extra ) );
    }

    /** Merge keys into the stored settings. */
    private function set( array $extra ): void {
        update_option( 'ai4d_topics_settings', array_merge( get_option( 'ai4d_topics_settings' ), $extra ) );
    }

    private function use_gateway(): void {
        $this->set( array( 'connection_mode' => 'gateway', 'gateway_url' => 'https://gw.example.com', 'gateway_key' => 'k' ) );
        $this->gateway = true;
    }

    private function http( array $args, string $url ) {
        if ( strpos( $url, 'similar' ) !== false ) {
            $id = 0;
            if ( preg_match( '#/wordpress-opengov/(\d+)/similar#', $url, $m ) ) {
                $id = (int) $m[1];
            } else {
                parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
                $id = (int) ( $q['article_id'] ?? 0 );
            }
            $this->calls[] = array( 'similar', $id );
            return ( $this->similar_answer )( $id );
        }
        if ( strpos( $url, '/extract' ) !== false ) {
            $body = json_decode( (string) ( $args['body'] ?? '' ), true );
            $id   = (int) ( $body['article_id'] ?? ( $body['input']['article_id'] ?? 0 ) );
            $this->calls[] = array( 'extract', $id );
            $answer     = ( $this->extract_answer )( $id );
            $this->now += $this->tick;
            return $answer;
        }
        $this->calls[] = array( 'other', $url );
        return new WP_Error( 'http_request_failed', 'recorded' );
    }

    private function response( int $code, array $body ): array {
        $text = ( $this->gateway && $code < 300 )
            ? wp_json_encode( array( 'output' => $body, 'metadata' => array( 'request_id' => 'r', 'tool_id' => 'topic-toolkit' ) ) )
            : wp_json_encode( $body );
        return array( 'response' => array( 'code' => $code ), 'headers' => array(), 'body' => $text );
    }

    private function ok(): array {
        return $this->response( 200, array(
            'normalized'       => array( array( 'topic_id' => 'waste', 'score' => 3.0, 'parent' => 'env', 'label' => 'L' ) ),
            'taxonomy_version' => 'v',
        ) );
    }

    private function refused(): array {
        if ( $this->gateway ) {
            return $this->response( 422, array( 'error' => array( 'source' => 'tool', 'code' => 'TOOL_ERROR', 'message' => 'x', 'tool_status' => 422 ) ) );
        }
        return $this->response( 422, array( 'detail' => 'bad field' ) );
    }

    private function unavailable(): WP_Error {
        return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
    }

    private function similar_ok(): array {
        return $this->response( 200, array( 'results' => array(), 'profile' => 'p', 'threshold' => 0.8 ) );
    }

    private function similar_fail(): array {
        return $this->response( 500, array( 'detail' => 'boom' ) );
    }

    private function article( string $body = 'Article body.', array $extra = array() ): int {
        return (int) self::factory()->post->create( array_merge( array(
            'post_type'    => 'ogd_article',
            'post_status'  => 'publish',
            'post_content' => $body,
        ), $extra ) );
    }

    /** n articles, IDs ascending. */
    private function articles( int $n ): array {
        $ids = array();
        for ( $i = 0; $i < $n; $i++ ) {
            $ids[] = $this->article( 'Article body ' . $i . '.' );
        }
        return $ids;
    }

    /** Store the hash of what would be sent now, as a successful send would. */
    private function mark_sent( int $id ): void {
        $extractor = new AI4D_Topics_Extractor();
        update_post_meta( $id, '_ai4d_sent_hash', AI4D_Topics_Extractor::payload_hash( $extractor->payload( get_post( $id ) ) ) );
    }

    private function set_similar( int $id, int $fetched_at ): void {
        update_post_meta( $id, '_ai4d_similar', wp_slash( wp_json_encode( array(
            'fetched_at' => $fetched_at, 'profile' => 'p', 'threshold' => 0.8, 'source_standard_clause' => false, 'items' => array(),
        ) ) ) );
    }

    private function set_retry( int $id, int $next_at, int $attempts = 1 ): void {
        update_post_meta( $id, '_ai4d_retry', wp_slash( wp_json_encode( array( 'attempts' => $attempts, 'next_at' => $next_at ) ) ) );
    }

    private function retry( int $id ): ?array {
        $r = json_decode( (string) get_post_meta( $id, '_ai4d_retry', true ), true );
        return is_array( $r ) ? $r : null;
    }

    private function clock(): callable {
        return function () {
            return $this->now;
        };
    }

    private function runner( ?AI4D_Topics_Extractor $extractor = null ): AI4D_Topics_Runner {
        return new AI4D_Topics_Runner( $extractor, null, $this->clock() );
    }

    /** One pass from a fresh request (start = the fake clock now) unless a start is given. */
    private function pass( ?float $start = null ): array {
        return $this->runner()->run_pass( $start ?? $this->now );
    }

    private function extracts(): array {
        $out = array();
        foreach ( $this->calls as $c ) {
            if ( $c[0] === 'extract' ) {
                $out[] = $c[1];
            }
        }
        return $out;
    }

    private function similars(): array {
        $out = array();
        foreach ( $this->calls as $c ) {
            if ( $c[0] === 'similar' ) {
                $out[] = $c[1];
            }
        }
        return $out;
    }

    /** The cron option read straight from the database (never the cache). */
    private function fresh_cron(): array {
        global $wpdb;
        $raw  = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cron'" );
        $cron = maybe_unserialize( $raw );
        return is_array( $cron ) ? $cron : array();
    }

    /** Write the cron option straight to the database, as another request would; the cache is untouched. */
    private function write_cron_directly( array $cron ): void {
        global $wpdb;
        $wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $cron ) ), array( 'option_name' => 'cron' ) );
    }

    private function add_event_directly( int $ts, string $hook ): void {
        $cron = $this->fresh_cron();
        $cron[ $ts ][ $hook ][ md5( serialize( array() ) ) ] = array( 'schedule' => false, 'args' => array() );
        uksort( $cron, function ( $a, $b ) {
            return strcmp( (string) $a, (string) $b );
        } );
        $this->write_cron_directly( $cron );
    }

    /** Timestamps of the hook's events in the fresh DB value, ascending. */
    private function events( string $hook = 'ai4d_topics_runner' ): array {
        $out = array();
        foreach ( $this->fresh_cron() as $ts => $hooks ) {
            if ( $ts === 'version' || ! is_array( $hooks ) || ! isset( $hooks[ $hook ] ) ) {
                continue;
            }
            foreach ( $hooks[ $hook ] as $unused ) {
                $out[] = (int) $ts;
            }
        }
        sort( $out );
        return $out;
    }

    private function clear_runner(): void {
        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_delete( 'cron', 'options' );
        wp_clear_scheduled_hook( 'ai4d_topics_runner' );
    }

    private function state(): array {
        return AI4D_Topics_Runner::state();
    }

    private function set_state( array $changes ): void {
        update_option( 'ai4d_topics_runner_state', array_merge( AI4D_Topics_Runner::state(), $changes ), false );
    }

    private function log_rows( ?string $type = null ): array {
        $rows = AI4D_Topics_Log::get_all();
        if ( $type === null ) {
            return $rows;
        }
        return array_values( array_filter( $rows, function ( $r ) use ( $type ) {
            return $r['type'] === $type;
        } ) );
    }

    private function log_text(): string {
        return implode( "\n", array_column( AI4D_Topics_Log::get_all(), 'message' ) );
    }

    // -------------------------------------------------------------- lifecycle

    public function test_inactive_schedules_nothing() {
        $this->settings( array( 'background_post_types' => array() ) );
        $this->clear_runner();
        wp_clear_scheduled_hook( 'ai4d_topics_daily' );

        $id = (int) self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => 'x' ) );
        wp_update_post( array( 'ID' => $id, 'post_content' => 'changed' ) );
        $this->article();
        wp_set_object_terms( $id, array( 'a-tag' ), 'post_tag' );

        $this->assertFalse( wp_next_scheduled( 'ai4d_topics_runner' ) );
        $this->assertSame( array(), $this->events() );
        $this->assertFalse( wp_next_scheduled( 'ai4d_topics_daily' ) );
        $this->assertSame( array(), $this->events( 'ai4d_topics_daily' ) );

        $r = $this->pass();
        $this->assertSame( 'inactive', $r['status'] );
        $this->assertNull( $r['next_run'] );
        $this->assertSame( array(), $this->calls );
        $this->assertSame( array(), $this->events() );
    }

    public function test_send_titles_alone_activates() {
        $this->settings( array( 'background_post_types' => array() ) );
        $this->assertSame( array(), $this->events() );
        $this->assertSame( array(), $this->events( 'ai4d_topics_daily' ) );

        $this->settings( array( 'background_post_types' => array(), 'send_titles' => true ) );

        $this->assertTrue( AI4D_Topics_Settings::runner_active() );
        $this->assertCount( 1, $this->events() );
        $this->assertCount( 1, $this->events( 'ai4d_topics_daily' ) );
    }

    public function test_settings_save_clears_events_when_switched_off() {
        $this->set( array( 'similar_show' => true ) );
        $this->assertCount( 1, $this->events() );
        $this->assertCount( 1, $this->events( 'ai4d_topics_daily' ) );

        $this->settings( array( 'background_post_types' => array() ) );

        $this->assertSame( array(), $this->events() );
        $this->assertSame( array(), $this->events( 'ai4d_topics_daily' ) );
    }

    public function test_deactivation_clears_all_three_events_lock_and_down_mark() {
        AI4D_Topics_Runner::schedule( 0 );
        wp_schedule_event( time(), 'daily', 'ai4d_topics_daily' );
        wp_schedule_single_event( time() + 30, 'ai4d_topics_taxonomy_refresh' );
        $this->assertNotNull( AI4D_Topics_Lock::acquire() );
        AI4D_Topics_Extractor::mark_toolkit_down();

        ai4d_topics_deactivate();

        $this->assertSame( array(), $this->events() );
        $this->assertSame( array(), $this->events( 'ai4d_topics_daily' ) );
        $this->assertSame( array(), $this->events( 'ai4d_topics_taxonomy_refresh' ) );
        $this->assertFalse( AI4D_Topics_Lock::held() );
        $this->assertFalse( AI4D_Topics_Extractor::toolkit_down() );
    }

    public function test_retry_cron_placeholder_gone() {
        $this->assertFalse( class_exists( 'AI4D_Topics_Retry_Cron' ) );
    }

    // --------------------------------------------------------------- triggers

    public function test_ogd_article_save_schedules_without_http() {
        $this->article();

        $events = $this->events();
        $this->assertCount( 1, $events );
        $this->assertLessThanOrEqual( time(), $events[0] );
        $this->assertSame( array(), $this->calls );
    }

    public function test_revision_and_autosave_do_not_schedule() {
        $id = (int) self::factory()->post->create( array( 'post_status' => 'draft', 'post_content' => 'Body.' ) );
        $this->clear_runner();

        _wp_put_post_revision( get_post( $id ) );
        _wp_put_post_revision( get_post( $id ), true );

        $this->assertSame( array(), $this->events() );
    }

    public function test_schedule_reads_cron_fresh_after_another_request_ran_the_event() {
        AI4D_Topics_Runner::schedule( 0 );
        $this->assertCount( 1, $this->events() );

        // Another request ran the event and removed it; this request's cache still has it.
        $cron = $this->fresh_cron();
        foreach ( $cron as $ts => $hooks ) {
            if ( is_array( $hooks ) ) {
                unset( $cron[ $ts ]['ai4d_topics_runner'] );
                if ( empty( $cron[ $ts ] ) ) {
                    unset( $cron[ $ts ] );
                }
            }
        }
        $this->write_cron_directly( $cron );
        $this->assertNotFalse( wp_next_scheduled( 'ai4d_topics_runner' ), 'the cache is stale' );
        $this->assertSame( array(), $this->events() );

        AI4D_Topics_Runner::schedule( 0 );

        $this->assertCount( 1, $this->events() );
    }

    public function test_schedule_does_not_rewrite_when_db_already_has_event() {
        wp_next_scheduled( 'ai4d_topics_runner' ); // prime the cache
        $ts = time() + 30;
        $this->add_event_directly( $ts, 'ai4d_topics_runner' );
        $writes = 0;
        add_action( 'update_option_cron', function () use ( &$writes ) {
            $writes++;
        } );

        $this->assertNull( AI4D_Topics_Runner::schedule( 60 ) );

        $this->assertSame( array( $ts ), $this->events() );
        $this->assertSame( 0, $writes );
    }

    public function test_pass_end_keeps_event_added_by_another_request() {
        $this->article();
        $unrelated = time() + 5000;
        wp_schedule_single_event( $unrelated, 'ai4d_test_unrelated' );
        $this->clear_runner();
        $this->extract_answer = function () {
            $this->add_event_directly( time(), 'ai4d_topics_runner' ); // another request's trigger
            return $this->ok();
        };

        $r = $this->pass();
        $this->assertSame( 'done', $r['status'] );
        $this->assertNull( $r['next_run'] );

        // wp-cron.php's own write after our hook returns.
        wp_unschedule_event( $unrelated, 'ai4d_test_unrelated' );

        $events = $this->events();
        $this->assertNotEmpty( $events );
        $this->assertLessThanOrEqual( time(), $events[0] );
        $this->assertSame( array(), $this->events( 'ai4d_test_unrelated' ) );
    }

    public function test_wait_beyond_fallback_moves_the_event() {
        $id = $this->article();
        $this->set_retry( $id, time() + 7200 );
        $this->set_similar( $id, time() );
        $this->clear_runner();

        $r = $this->pass();

        $this->assertSame( array(), $this->calls );
        $this->assertEqualsWithDelta( time() + 7200, $r['next_run'], 5 );
        $events = $this->events();
        $this->assertCount( 1, $events );
        $this->assertEqualsWithDelta( time() + 7200, $events[0], 5 );
    }

    public function test_consultation_edit_schedules() {
        $cid = (int) self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => 'Consultation.' ) );
        wp_set_object_terms( $cid, array( 'deliberation' ), 'post_tag' );
        $this->clear_runner();

        wp_update_post( array( 'ID' => $cid, 'post_content' => 'Consultation, edited.' ) );

        $this->assertCount( 1, $this->events() );
    }

    public function test_tag_change_on_inline_type_schedules() {
        $id = (int) self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => 'Body.' ) );
        $this->clear_runner();

        wp_set_object_terms( $id, array( 'some-tag' ), 'post_tag' );

        $this->assertCount( 1, $this->events() );
    }

    public function test_trash_and_delete_schedule() {
        $id = $this->article();

        $this->clear_runner();
        wp_trash_post( $id );
        $this->assertCount( 1, $this->events(), 'trash' );

        $this->clear_runner();
        wp_untrash_post( $id );
        $this->assertCount( 1, $this->events(), 'untrash' );

        $this->clear_runner();
        wp_delete_post( $id, true );
        $this->assertCount( 1, $this->events(), 'delete' );
    }

    public function test_trigger_exception_is_logged_and_save_continues() {
        $this->clear_runner();
        add_filter( 'pre_schedule_event', function () {
            throw new RuntimeException( 'cron broken' );
        } );

        $id = wp_insert_post( array( 'post_type' => 'ogd_article', 'post_status' => 'publish', 'post_title' => 'T', 'post_content' => 'Body.' ) );

        $this->assertIsInt( $id );
        $this->assertGreaterThan( 0, $id );
        $this->assertSame( 'publish', get_post_status( $id ) );
        $this->assertNotEmpty( $this->log_rows( 'runner_error' ) );
        $this->assertStringContainsString( 'cron broken', $this->log_text() );
    }

    public function test_runner_state_write_does_not_fire_settings_trigger() {
        $this->article();
        $this->clear_runner();
        $fired = 0;
        foreach ( array( 'update_option_ai4d_topics_settings', 'add_option_ai4d_topics_settings', 'pre_update_option_ai4d_topics_settings' ) as $hook ) {
            add_filter( $hook, function ( $v = null ) use ( &$fired ) {
                $fired++;
                return $v;
            } );
        }

        $r = $this->pass();

        $this->assertSame( 'done', $r['status'] );
        $this->assertNotNull( $this->state()['last_pass'] );
        $this->assertSame( 0, $fired );
        $this->assertSame( array(), $this->events() );
    }

    public function test_unchanged_settings_save_schedules_a_pass() {
        $this->clear_runner();

        update_option( 'ai4d_topics_settings', get_option( 'ai4d_topics_settings' ) );

        $this->assertCount( 1, $this->events() );
    }

    // ------------------------------------------------------------ loop guards

    public function test_dry_run_sends_and_schedules_nothing() {
        $this->article();
        $this->set( array( 'dry_run' => true ) );
        $this->clear_runner();

        $r = $this->pass();

        $this->assertSame( 'dry_run', $r['status'] );
        $this->assertNull( $r['next_run'] );
        $this->assertSame( array(), $this->calls );
        $this->assertSame( array(), $this->events() );
        $this->assertSame( array(), $this->log_rows() );
    }

    public function test_not_configured_sends_and_schedules_nothing() {
        $this->article();
        $this->set( array( 'backend_url' => '' ) );
        $this->clear_runner();

        $r = $this->pass();

        $this->assertSame( 'not_configured', $r['status'] );
        $this->assertNull( $r['next_run'] );
        $this->assertSame( array(), $this->calls );
        $this->assertSame( array(), $this->events() );
    }

    public function test_late_pass_retries_in_60s_then_forces_one_call() {
        $this->articles( 3 );

        foreach ( array( 1, 2 ) as $n ) {
            $this->clear_runner();
            $r = $this->pass( $this->now - 40 );
            $this->assertSame( 'late', $r['status'], "pass $n" );
            $this->assertEqualsWithDelta( time() + 60, $r['next_run'], 5 );
            $events = $this->events();
            $this->assertCount( 1, $events );
            $this->assertEqualsWithDelta( time() + 60, $events[0], 5 );
            $this->assertSame( array(), $this->calls );
            $this->assertSame( array(), $this->log_rows() );
            $this->assertSame( $n, $this->state()['late_streak'] );
        }

        $this->clear_runner();
        $r = $this->pass( $this->now - 40 );
        $this->assertCount( 1, $this->calls );
        $this->assertSame( 1, $r['sent'] );
        $this->assertSame( 'more', $r['status'] );

        $this->pass();
        $this->assertSame( 0, $this->state()['late_streak'] );
    }

    public function test_late_is_judged_by_the_first_due_call() {
        $this->use_gateway();
        $id = $this->article();
        $this->mark_sent( $id );

        $r = $this->pass( $this->now - 30 );

        $this->assertNotSame( 'late', $r['status'] );
        $this->assertSame( array( $id ), $this->similars() );
        $this->assertSame( array(), $this->extracts() );
        $this->assertSame( 1, $r['refreshed'] );
    }

    public function test_only_waiting_articles_schedules_earliest() {
        $a = $this->article();
        $b = $this->article();
        set_transient( 'ai4d_topics_inflight_' . $a, time(), 60 );
        $this->set_retry( $b, time() + 3600 );
        $this->set_similar( $a, time() );
        $this->set_similar( $b, time() );
        $this->clear_runner();

        $r = $this->pass();

        $this->assertSame( array(), $this->calls );
        $this->assertSame( 'done', $r['status'] );
        $this->assertEqualsWithDelta( time() + 60, $r['next_run'], 5 );
        $events = $this->events();
        $this->assertCount( 1, $events );
        $this->assertEqualsWithDelta( time() + 60, $events[0], 5 );
    }

    public function test_skipped_article_not_out_of_date() {
        $this->set( array( 'skip_titles' => array( 'Γενικές Παρατηρήσεις' ) ) );
        $empty = $this->article( '' );
        $skip  = $this->article( 'Body.', array( 'post_title' => 'ΓΕΝΙΚΕΣ ΠΑΡΑΤΗΡΗΣΕΙΣ' ) );
        $good  = $this->article();

        $scan = $this->runner()->scan();

        $this->assertSame( 1, $scan['eligible'] );
        $this->assertSame( array( $good ), $scan['out_of_date'] );
        $this->pass();
        $this->assertNotContains( $empty, $this->extracts() );
        $this->assertNotContains( $skip, $this->extracts() );
    }

    public function test_stored_hash_equals_scan_hash_no_resend_loop() {
        $this->set( array( 'send_titles' => true, 'send_groups' => true ) );
        $parent = (int) self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Consultation', 'post_content' => 'C.' ) );
        $this->article( 'One.', array( 'post_parent' => $parent, 'post_title' => 'First' ) );
        $this->article( 'Two.', array( 'post_parent' => $parent, 'post_title' => 'Second &amp; more' ) );

        $first = $this->pass();
        $this->assertSame( 2, $first['sent'] );

        $this->calls = array();
        $second      = $this->pass();
        $this->assertSame( 0, $second['sent'] );
        $this->assertSame( 'done', $second['status'] );
        $this->assertNull( $second['next_run'] );
        $this->assertSame( array(), $this->calls );
        $this->assertSame( array(), $this->runner()->scan()['out_of_date'] );
    }

    public function test_45s_rule_from_request_start() {
        $this->use_gateway();
        $this->articles( 4 );
        $this->tick = 6;

        $r = $this->pass();
        $this->assertSame( 2, $r['sent'] );
        $this->assertSame( 'more', $r['status'] );
        $this->assertLessThanOrEqual( time(), $r['next_run'] );

        $r = $this->pass( $this->now - 8 );
        $this->assertSame( 1, $r['sent'] );
        $this->assertSame( 'more', $r['status'] );
    }

    public function test_45s_boundary() {
        $this->use_gateway();
        $this->articles( 3 );
        $this->tick = 1;

        $r = $this->pass( $this->now - 10 );
        $this->assertSame( 1, $r['sent'] );

        $r = $this->pass( $this->now - 10.5 );
        $this->assertSame( 'late', $r['status'] );
        $this->assertSame( 0, $r['sent'] );
    }

    public function test_batches_over_200() {
        $ids = array();
        for ( $i = 0; $i < 205; $i++ ) {
            $ids[] = $this->article( 'Body ' . $i . '.' );
        }
        sort( $ids );

        $scan = $this->runner()->scan();
        $this->assertSame( 205, $scan['eligible'] );
        $this->assertSame( $ids, $scan['out_of_date'] );

        $this->tick = 1; // 16 calls fit in a direct-mode pass
        $passes     = 0;
        do {
            $r = $this->pass();
            $passes++;
        } while ( $r['status'] === 'more' && $passes < 60 );

        $this->assertGreaterThan( 2, $passes );
        $sent = $this->extracts();
        $this->assertCount( 205, $sent );
        $this->assertSame( $ids, $sent ); // each once, in ID order
        $this->assertSame( array(), $this->runner()->scan()['out_of_date'] );
    }

    public function test_pass_without_request_time_uses_clock() {
        $a = $this->article();
        unset( $_SERVER['REQUEST_TIME_FLOAT'] );
        $r = $this->runner()->run_pass();
        $this->assertSame( 1, $r['sent'] );
        $this->assertSame( array( $a ), $this->extracts() );

        // A "Run now" call long after its request began passes its own start.
        $b = $this->article();
        $_SERVER['REQUEST_TIME_FLOAT'] = $this->now - 600;
        $r = $this->runner()->run_pass( $this->now );
        $this->assertSame( 1, $r['sent'] );
        $this->assertSame( array( $a, $b ), $this->extracts() );
    }

    public function test_due_work_but_no_call_is_no_progress() {
        $this->article();
        $this->clear_runner();
        $reads = 0;
        $base  = $this->now;
        // The first clock read finds the pass on time; by the call, 40 s have gone.
        $clock = function () use ( &$reads, $base ) {
            $reads++;
            return $reads === 1 ? $base : $base + 40;
        };

        $r = ( new AI4D_Topics_Runner( null, null, $clock ) )->run_pass( $base );

        $this->assertSame( 'no_progress', $r['status'] );
        $this->assertSame( array(), $this->calls );
        $this->assertEqualsWithDelta( time() + 900, $r['next_run'], 5 );
        $this->assertEqualsWithDelta( time() + 900, $this->events()[0], 5 );
        $this->assertStringContainsString( 'runner_no_progress', $this->log_text() );
        $this->assertCount( 1, $this->log_rows() );
    }

    // --------------------------------------------------------------- failures

    public function test_timeout_sets_retry_and_reschedules() {
        $id = $this->article();
        $this->article();
        $this->extract_answer = function () {
            return $this->unavailable();
        };
        $this->clear_runner();

        $r = $this->pass();

        $this->assertSame( array( $id ), $this->extracts(), 'unavailable stops the pass' );
        $retry = $this->retry( $id );
        $this->assertSame( 1, $retry['attempts'] );
        $this->assertEqualsWithDelta( time() + 300, $retry['next_at'], 5 );
        $this->assertSame( 1, $this->state()['failures'] );
        $this->assertTrue( AI4D_Topics_Extractor::toolkit_down() );
        $this->assertSame( AI4D_Topics_Extractor::toolkit_down_until(), $r['next_run'] );
        $this->assertSame( array( AI4D_Topics_Extractor::toolkit_down_until() ), $this->events() );
    }

    public function test_failing_lowest_id_does_not_block_others() {
        list( $a, $b, $c ) = $this->articles( 3 );
        $this->extract_answer = function ( $id ) use ( $a ) {
            return $id === $a ? $this->unavailable() : $this->ok();
        };

        $this->pass();
        $this->assertSame( array( $a ), $this->extracts() );
        delete_transient( 'ai4d_topics_toolkit_down' );

        $r = $this->pass();
        $this->assertSame( array( $a, $b, $c ), $this->extracts() );
        $this->assertSame( 2, $r['sent'] );
    }

    public function test_failure_count_survives_passes_and_pauses_at_3() {
        $this->articles( 4 );
        $this->extract_answer = function () {
            return $this->unavailable();
        };

        foreach ( array( 1, 2, 3 ) as $n ) {
            $this->pass();
            $this->assertSame( $n, $this->state()['failures'] );
            delete_transient( 'ai4d_topics_toolkit_down' );
        }
        $paused_until = $this->state()['paused_until'];
        $this->assertEqualsWithDelta( time() + 900, $paused_until, 5 );

        $this->calls = array();
        $this->clear_runner();
        $r = $this->pass();
        $this->assertSame( 0, $r['sent'] );
        $this->assertSame( 'paused', $r['status'] );
        $this->assertSame( $paused_until, $r['next_run'] );
        $this->assertSame( array(), $this->calls );
        $this->assertSame( array( $paused_until ), $this->events() );
    }

    public function test_refusal_mapping() {
        $this->use_gateway();
        list( $a, $b, $c, $d ) = $this->articles( 4 );
        $answers = array(
            $a => $this->refused(),
            $b => $this->response( 404, array() ),
            $c => $this->response( 400, array( 'error' => array( 'source' => 'gateway', 'code' => 'INVALID_REQUEST', 'message' => 'x' ) ) ),
            $d => $this->unavailable(),
        );
        // HTML proxy page body for the 404.
        $answers[ $b ]['body'] = '<html>Not Found</html>';
        $this->extract_answer = function ( $id ) use ( $answers ) {
            return $answers[ $id ];
        };

        for ( $i = 0; $i < 4; $i++ ) {
            $this->pass();
            delete_transient( 'ai4d_topics_toolkit_down' );
        }

        $this->assertSame( array( $a, $b, $c, $d ), $this->extracts() );
        $this->assertNotSame( '', get_post_meta( $a, '_ai4d_failed_hash', true ) );
        $this->assertNull( $this->retry( $a ) );
        foreach ( array( $b, $c, $d ) as $id ) {
            $this->assertSame( '', get_post_meta( $id, '_ai4d_failed_hash', true ), "article $id" );
            $this->assertNotNull( $this->retry( $id ), "article $id" );
        }

        // Direct mode: a 4xx with the toolkit's JSON shape is refused, an HTML 4xx is not.
        $this->settings();
        $this->gateway = false;
        $this->set_state( array( 'paused_until' => 0, 'failures' => 0 ) ); // three unavailable failures paused the runner
        $e = $this->article();
        $f = $this->article();
        $this->extract_answer = function ( $id ) use ( $e ) {
            return $id === $e ? $this->refused() : array( 'response' => array( 'code' => 403 ), 'headers' => array(), 'body' => '<html>Forbidden</html>' );
        };
        $this->pass();
        $this->assertNotSame( '', get_post_meta( $e, '_ai4d_failed_hash', true ) );
        $this->assertSame( '', get_post_meta( $f, '_ai4d_failed_hash', true ) );
        $this->assertNotNull( $this->retry( $f ) );
    }

    public function test_three_refusals_pause_and_clear_streak_hashes() {
        list( $a, $b, $c, $d ) = $this->articles( 4 );
        $this->extract_answer = function () {
            return $this->refused();
        };
        $this->clear_runner();

        $r = $this->pass();

        $this->assertSame( array( $a, $b, $c ), $this->extracts(), 'the pass ends at the streak' );
        foreach ( array( $a, $b, $c ) as $id ) {
            $this->assertSame( '', get_post_meta( $id, '_ai4d_failed_hash', true ) );
        }
        $state = $this->state();
        $this->assertEqualsWithDelta( time() + 900, $state['paused_until'], 5 );
        $this->assertSame( 1, $state['systemic_level'] );
        $this->assertSame( array( $a, $b, $c ), $state['last_refused_streak'] );
        $this->assertSame( array(), $state['refused_streak'] );
        $this->assertSame( 'paused', $r['status'] );
        $this->assertSame( $state['paused_until'], $r['next_run'] );
        $this->assertSame( array( $state['paused_until'] ), $this->events() );
    }

    public function test_same_refusal_streak_keeps_hashes_and_moves_on() {
        list( $a, $b, $c, $d ) = $this->articles( 4 );
        $this->extract_answer = function ( $id ) use ( $d ) {
            return $id === $d ? $this->ok() : $this->refused();
        };

        $this->pass();
        $this->assertSame( 1, $this->state()['systemic_level'] );
        $this->set_state( array( 'paused_until' => 0 ) );

        $this->calls = array();
        $r           = $this->pass();

        $this->assertSame( array( $a, $b, $c, $d ), $this->extracts() );
        foreach ( array( $a, $b, $c ) as $id ) {
            $this->assertNotSame( '', get_post_meta( $id, '_ai4d_failed_hash', true ) );
        }
        $this->assertSame( 1, $r['sent'] );
        $state = $this->state();
        $this->assertSame( 0, $state['paused_until'] );
        $this->assertSame( 0, $state['systemic_level'] );
        $this->assertStringContainsString( 'refused individually', $this->log_text() );
    }

    public function test_systemic_refusal_keeps_nothing_failed() {
        $ids = $this->articles( 6 );
        $this->extract_answer = function () {
            return $this->refused();
        };

        $pauses = array();
        for ( $i = 0; $i < 6; $i++ ) {
            $this->set_state( array( 'paused_until' => 0 ) );
            $this->pass();
            $pauses[] = $this->state()['paused_until'] - time();
        }

        $expected = array( 900, 3600, 21600, 21600, 21600, 21600 );
        foreach ( $expected as $i => $seconds ) {
            $this->assertEqualsWithDelta( $seconds, $pauses[ $i ], 5, "pass $i" );
        }
        foreach ( $ids as $id ) {
            $this->assertSame( '', get_post_meta( $id, '_ai4d_failed_hash', true ), "article $id" );
        }
    }

    public function test_held_hashes_cleared_by_next_different_streak() {
        list( $a, $b, $c, $d ) = $this->articles( 6 );
        $this->extract_answer = function ( $id ) use ( $a, $d ) {
            if ( $id === $d ) {
                $this->seen['held']        = AI4D_Topics_Runner::state()['held'];
                $this->seen['a_hash_kept'] = get_post_meta( $a, '_ai4d_failed_hash', true ) !== '';
            }
            return $this->refused();
        };

        $this->pass();
        $this->set_state( array( 'paused_until' => 0 ) );
        $this->seen = array();
        $this->pass();

        // While the second streak (d, e, f) was being sent, a-c were held with their hashes...
        $this->assertSame( array( $a, $b, $c ), $this->seen['held'] );
        $this->assertTrue( $this->seen['a_hash_kept'] );
        // ...and that different streak cleared them.
        $state = $this->state();
        $this->assertSame( array(), $state['held'] );
        foreach ( array( $a, $b, $c ) as $id ) {
            $this->assertSame( '', get_post_meta( $id, '_ai4d_failed_hash', true ) );
        }
    }

    public function test_success_resets_systemic_level_and_held() {
        list( $a, $b, $c, $d ) = $this->articles( 4 );
        $this->extract_answer = function ( $id ) use ( $d ) {
            if ( $id === $d ) {
                $this->seen['held'] = AI4D_Topics_Runner::state()['held'];
                return $this->ok();
            }
            return $this->refused();
        };

        $this->pass();
        $this->set_state( array( 'paused_until' => 0 ) );
        $this->pass();

        $this->assertSame( array( $a, $b, $c ), $this->seen['held'] );
        $state = $this->state();
        $this->assertSame( 0, $state['systemic_level'] );
        $this->assertSame( array(), $state['held'] );
        $this->assertSame( array(), $state['last_refused_streak'] );
        $this->assertSame( array(), $state['refused_streak'] );
    }

    public function test_streak_ignores_unavailable_and_skips() {
        list( $a, $b, $c, $d, $e ) = $this->articles( 5 );
        $this->extract_answer = function ( $id ) use ( $b, $c, $d ) {
            if ( $id === $b ) {
                return $this->unavailable();
            }
            if ( $id === $c ) {
                wp_trash_post( $d ); // skipped at its turn
            }
            return $this->refused();
        };

        $this->pass();
        $this->assertSame( array( $a ), $this->state()['refused_streak'] );
        delete_transient( 'ai4d_topics_toolkit_down' );
        $r = $this->pass();

        $this->assertSame( array( $a, $b, $c, $e ), $this->extracts() );
        $this->assertSame( 1, $r['skipped'] );
        $state = $this->state();
        $this->assertSame( array( $a, $c, $e ), $state['last_refused_streak'] );
        $this->assertSame( 1, $state['systemic_level'] );
        $this->assertEqualsWithDelta( time() + 900, $state['paused_until'], 5 );
    }

    public function test_plugin_error_gets_retry_and_pass_continues() {
        list( $a, $b, $c ) = $this->articles( 3 );
        $this->extract_answer = function ( $id ) use ( $a, $b ) {
            if ( $id === $a ) {
                throw new RuntimeException( 'broken payload' );
            }
            if ( $id === $b ) {
                $this->seen['failures'] = AI4D_Topics_Runner::state()['failures'];
            }
            return $this->ok();
        };

        $r = $this->pass();

        $this->assertSame( 1, $this->retry( $a )['attempts'] );
        $this->assertSame( 1, $this->seen['failures'], 'failures after the plugin error, before the next success' );
        $this->assertFalse( AI4D_Topics_Extractor::toolkit_down() );
        $this->assertSame( array( $a, $b, $c ), $this->extracts() );
        $this->assertSame( 2, $r['sent'] );
        $this->assertSame( 1, $r['failed'] );
        $this->assertEqualsWithDelta( time() + 300, $r['next_run'], 5 );
    }

    public function test_retry_failed_clears_failed_and_retry_state() {
        list( $a, $b, $c ) = $this->articles( 3 );
        update_post_meta( $a, '_ai4d_failed_hash', 'h' );
        $this->set_retry( $b, time() + 300 );

        $this->assertSame( 2, AI4D_Topics_Runner::retry_failed() );

        $this->assertSame( '', get_post_meta( $a, '_ai4d_failed_hash', true ) );
        $this->assertSame( '', get_post_meta( $b, '_ai4d_retry', true ) );
        $this->assertSame( array( $a, $b, $c ), $this->runner()->scan()['out_of_date'] );
    }

    public function test_deleted_before_turn_is_skipped() {
        list( $a, $b, $c ) = $this->articles( 3 );
        $this->extract_answer = function ( $id ) use ( $a, $b ) {
            if ( $id === $a ) {
                wp_delete_post( $b, true );
            }
            return $this->ok();
        };

        $r = $this->pass();

        $this->assertSame( array( $a, $c ), $this->extracts() );
        $this->assertSame( 2, $r['sent'] );
        $this->assertSame( 1, $r['skipped'] );
    }

    public function test_success_resets_failures() {
        $this->article();
        $this->set_state( array( 'failures' => 2 ) );

        $this->pass();

        $this->assertSame( 0, $this->state()['failures'] );
    }

    // --------------------------------------------------- crash safety (d. 14)

    public function test_fallback_event_left_when_pass_dies() {
        $this->article();
        $this->clear_runner();
        add_action( 'pre_get_posts', function () {
            throw new RuntimeException( 'scan broke' );
        } );

        $r = $this->pass();
        $this->assertSame( 'error', $r['status'] );
        $events = $this->events();
        $this->assertCount( 1, $events );
        $this->assertEqualsWithDelta( time() + 900, $events[0], 5 );
        $this->assertSame( 1, $this->state()['error_streak'] );
        $this->assertCount( 1, $this->log_rows( 'runner_error' ) );

        $this->clear_runner(); // wp-cron.php removes the event it runs
        $this->pass();
        $events = $this->events();
        $this->assertCount( 1, $events );
        $this->assertEqualsWithDelta( time() + 3600, $events[0], 5 );
        $this->assertSame( 2, $this->state()['error_streak'] );
        $this->assertCount( 2, $this->log_rows( 'runner_error' ) );
    }

    public function test_fallback_removed_when_nothing_waiting() {
        $r = $this->pass();

        $this->assertSame( 'done', $r['status'] );
        $this->assertSame( array(), $this->events() );
    }

    public function test_crash_marker_gives_retry_and_logs() {
        list( $a, $b, $c ) = $this->articles( 3 );
        $this->clear_runner();
        $this->set_state( array( 'current' => array( 'id' => $b ) ) );
        $this->extract_answer = function () {
            $this->seen['events'] = $this->events();
            return $this->ok();
        };

        $r = $this->pass();

        $this->assertSame( 1, $this->retry( $b )['attempts'] );
        $this->assertSame( 1, substr_count( $this->log_text(), 'runner_crashed (article ' . $b . ')' ) );
        $this->assertSame( array( $a, $c ), $this->extracts() );
        $this->assertSame( 2, $r['sent'] );
        // The crash raised the error streak, so this pass's fallback was the 1 h one.
        $this->assertEqualsWithDelta( time() + 3600, $this->seen['events'][0], 5 );
        $this->assertNull( $this->state()['current'] );
        $this->assertSame( 0, $this->state()['error_streak'] );
    }

    public function test_retry_written_once_per_outcome() {
        $a = $this->article();
        $this->extract_answer = function () {
            return $this->unavailable();
        };
        $this->pass();
        $this->assertSame( 1, $this->retry( $a )['attempts'] );

        delete_transient( 'ai4d_topics_toolkit_down' );
        $b         = $this->article();
        $c         = $this->article();
        $extractor = new AI4D_Test_Scripted_Extractor();
        $extractor->outcomes = array( $b => 'skipped', $c => 'duplicate' );
        $r = $this->runner( $extractor )->run_pass( $this->now );

        $this->assertSame( array( $b, $c ), $extractor->ran );
        $this->assertSame( 2, $r['skipped'] );
        $this->assertNull( $this->retry( $b ) );
        $this->assertNull( $this->retry( $c ) );
        $this->assertSame( 1, $this->retry( $a )['attempts'] );
    }

    public function test_cron_callback_accepts_empty_arg() {
        $a = $this->article();
        do_action( 'ai4d_topics_runner' );
        $this->assertSame( array( $a ), $this->extracts() );

        $b = $this->article();
        do_action_ref_array( 'ai4d_topics_runner', array() );
        $this->assertSame( array( $a, $b ), $this->extracts() );
    }

    public function test_state_read_fresh_after_lock() {
        global $wpdb;
        $this->article();
        $this->set_state( array( 'paused_until' => 0 ) );
        get_option( 'ai4d_topics_runner_state' ); // prime the cache
        $until = time() + 500;
        $wpdb->update(
            $wpdb->options,
            array( 'option_value' => maybe_serialize( array_merge( AI4D_Topics_Runner::state(), array( 'paused_until' => $until ) ) ) ),
            array( 'option_name' => 'ai4d_topics_runner_state' )
        );

        $r = $this->pass();

        $this->assertSame( 'paused', $r['status'] );
        $this->assertSame( $until, $r['next_run'] );
        $this->assertSame( array(), $this->calls );
    }

    public function test_retry_failed_resets_pauses_and_schedules() {
        $this->set_state( array(
            'paused_until'        => time() + 900,
            'failures'            => 3,
            'refused_streak'      => array( 1 ),
            'last_refused_streak' => array( 1, 2, 3 ),
            'held'                => array( 1, 2, 3 ),
            'systemic_level'      => 2,
            'error_streak'        => 2,
            'late_streak'         => 2,
        ) );
        $this->clear_runner();

        AI4D_Topics_Runner::retry_failed();

        $state = $this->state();
        $this->assertSame( 0, $state['paused_until'] );
        $this->assertSame( 0, $state['failures'] );
        $this->assertSame( array(), $state['refused_streak'] );
        $this->assertSame( array(), $state['last_refused_streak'] );
        $this->assertSame( array(), $state['held'] );
        $this->assertSame( 0, $state['systemic_level'] );
        $this->assertSame( 0, $state['error_streak'] );
        $this->assertSame( 0, $state['late_streak'] );
        $events = $this->events();
        $this->assertCount( 1, $events );
        $this->assertLessThanOrEqual( time(), $events[0] );
    }

    // ------------------------------------------------------------------- lock

    public function test_lock_held_reschedules_in_60s() {
        $this->article();
        $token = AI4D_Topics_Lock::acquire();
        $this->clear_runner();

        $r = $this->pass();

        $this->assertSame( 'busy', $r['status'] );
        $this->assertEqualsWithDelta( time() + 60, $r['next_run'], 5 );
        $events = $this->events();
        $this->assertCount( 1, $events );
        $this->assertEqualsWithDelta( time() + 60, $events[0], 5 );
        $this->assertSame( array(), $this->calls );
        $this->assertTrue( AI4D_Topics_Lock::held(), 'another holder keeps its lock' );
        AI4D_Topics_Lock::release( $token );
    }

    public function test_pass_that_throws_releases_lock() {
        $this->article();
        add_action( 'pre_get_posts', function () {
            throw new RuntimeException( 'scan broke' );
        } );

        $r = $this->pass();

        $this->assertSame( 'error', $r['status'] );
        $this->assertFalse( AI4D_Topics_Lock::held() );
    }

    // ------------------------------------------------------------ suggestions

    public function test_successful_save_marks_refresh_and_schedules() {
        add_action( 'transition_post_status', array( ai4d_topics_extractor(), 'on_transition_post_status' ), 10, 3 );
        $id = (int) self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => 'Inline article.' ) );

        $this->assertSame( array( $id ), $this->extracts() );
        $this->assertEqualsWithDelta( time(), (int) get_option( 'ai4d_topics_similar_refresh_at' ), 5 );

        // The listener alone schedules a pass.
        $this->clear_runner();
        delete_option( 'ai4d_topics_similar_refresh_at' );
        do_action( 'ai4d_topics_sent', $id );
        $this->assertEqualsWithDelta( time(), (int) get_option( 'ai4d_topics_similar_refresh_at' ), 5 );
        $this->assertCount( 1, $this->events() );
    }

    public function test_refresh_due_oldest_first_missing_first() {
        list( $a, $b, $c ) = $this->articles( 3 );
        foreach ( array( $a, $b, $c ) as $id ) {
            $this->mark_sent( $id );
        }
        $this->set_similar( $a, time() - 100 );
        $this->set_similar( $c, time() - 500 );
        update_option( 'ai4d_topics_similar_refresh_at', time() );

        $r = $this->pass();

        $this->assertSame( array( $b, $c, $a ), $this->similars() );
        $this->assertSame( 3, $r['refreshed'] );
        $this->assertSame( array(), $this->extracts() );
    }

    public function test_daily_marks_refresh_and_schedules() {
        $this->clear_runner();
        delete_option( 'ai4d_topics_similar_refresh_at' );

        do_action( 'ai4d_topics_daily' );

        $this->assertEqualsWithDelta( time(), (int) get_option( 'ai4d_topics_similar_refresh_at' ), 5 );
        $this->assertCount( 1, $this->events() );
    }

    public function test_no_refresh_while_articles_out_of_date() {
        $this->articles( 3 );
        $this->tick = 20;

        $r = $this->pass();

        $this->assertSame( 1, $r['sent'] );
        $this->assertSame( 'more', $r['status'] );
        $this->assertSame( array(), $this->similars() );
    }

    public function test_refresh_runs_while_one_article_waits_on_retry() {
        $a = $this->article();
        $b = $this->article();
        $this->set_retry( $a, time() + 3600 );
        $this->mark_sent( $b );

        $r = $this->pass();

        $this->assertSame( array(), $this->extracts() );
        $this->assertContains( $b, $this->similars() );
        $this->assertEqualsWithDelta( time() + 3600, $r['next_run'], 5 );
    }

    public function test_similar_failure_stops_refreshes_this_pass_and_not_counted() {
        list( $a, $b, $c ) = $this->articles( 3 );
        foreach ( array( $a, $b, $c ) as $id ) {
            $this->mark_sent( $id );
        }
        $this->similar_answer = function () {
            return $this->similar_fail();
        };

        $r = $this->pass();

        $this->assertSame( array( $a ), $this->similars() );
        $state = $this->state();
        $this->assertSame( 0, $state['failures'] );
        $this->assertFalse( AI4D_Topics_Extractor::toolkit_down() );
        $this->assertEqualsWithDelta( time() + 900, $state['similar_paused_until'], 5 );
        $this->assertCount( 1, $this->log_rows() );
        $this->assertSame( $state['similar_paused_until'], $r['next_run'] );

        $this->calls = array();
        $this->clear_runner();
        $r = $this->pass();
        $this->assertSame( array(), $this->calls );
        $this->assertSame( $state['similar_paused_until'], $r['next_run'] );
        $this->assertSame( array( $state['similar_paused_until'] ), $this->events() );
    }

    public function test_similar_refresh_that_throws_is_that_articles_failure() {
        list( $a, $b, $c ) = $this->articles( 3 );
        foreach ( array( $a, $b, $c ) as $id ) {
            $this->mark_sent( $id );
        }
        $this->similar_answer = function ( $id ) use ( $a ) {
            if ( $id === $a ) {
                throw new RuntimeException( 'similar filter broke' );
            }
            return $this->similar_ok();
        };

        $r = $this->pass();

        $this->assertNotSame( 'error', $r['status'] );
        $this->assertSame( array( $a ), $this->similars() );
        $retry = json_decode( (string) get_post_meta( $a, '_ai4d_similar_retry', true ), true );
        $this->assertSame( 1, $retry['attempts'] );
        $this->assertEqualsWithDelta( time() + 300, $retry['next_at'], 5 );
        $state = $this->state();
        $this->assertNull( $state['current'] );
        $this->assertSame( 0, $state['failures'] );
        $this->assertSame( 0, $state['error_streak'] );
        $this->assertFalse( AI4D_Topics_Extractor::toolkit_down() );
        $this->assertEqualsWithDelta( time() + 900, $state['similar_paused_until'], 5 );
        $rows = $this->log_rows();
        $this->assertCount( 1, $rows );
        $this->assertSame( $a, $rows[0]['post_id'] );
        $this->assertStringContainsString( 'similar filter broke', $rows[0]['message'] );

        // After the pause: the others are refreshed, the failed one waits on its retry.
        $this->set_state( array( 'similar_paused_until' => 0 ) );
        $this->calls = array();
        $r           = $this->pass();
        $this->assertSame( array( $b, $c ), $this->similars() );
        $this->assertSame( 2, $r['refreshed'] );
        $this->assertStringNotContainsString( 'runner_crashed', $this->log_text() );
    }

    public function test_similar_pause_escalates_and_resets_on_success() {
        list( $a, $b ) = $this->articles( 2 );
        $this->mark_sent( $a );
        $this->mark_sent( $b );
        $this->similar_answer = function () {
            return $this->similar_fail();
        };

        $this->pass();
        $this->assertEqualsWithDelta( time() + 900, $this->state()['similar_paused_until'], 5 );
        $this->set_state( array( 'similar_paused_until' => 0 ) );
        $this->pass();
        $this->assertEqualsWithDelta( time() + 3600, $this->state()['similar_paused_until'], 5 );
        $this->assertSame( 2, $this->state()['similar_level'] );

        $this->set_state( array( 'similar_paused_until' => 0 ) );
        $this->similar_answer = function () {
            return $this->similar_ok();
        };
        delete_post_meta( $a, '_ai4d_similar_retry' );
        delete_post_meta( $b, '_ai4d_similar_retry' );
        $this->pass();
        $this->assertSame( 0, $this->state()['similar_level'] );
    }

    public function test_settings_change_of_similar_keys_marks_refresh() {
        delete_option( 'ai4d_topics_similar_refresh_at' );
        $this->set( array( 'display_top_n' => 7 ) );
        $this->assertFalse( get_option( 'ai4d_topics_similar_refresh_at' ) );

        $this->set( array( 'similar_min_percentile' => '95' ) );
        $this->assertEqualsWithDelta( time(), (int) get_option( 'ai4d_topics_similar_refresh_at' ), 5 );

        delete_option( 'ai4d_topics_similar_refresh_at' );
        $this->set( array( 'similar_show' => true ) );
        $this->assertEqualsWithDelta( time(), (int) get_option( 'ai4d_topics_similar_refresh_at' ), 5 );

        delete_option( 'ai4d_topics_similar_refresh_at' );
        $this->use_gateway();
        $this->assertEqualsWithDelta( time(), (int) get_option( 'ai4d_topics_similar_refresh_at' ), 5 );
    }

    public function test_same_keys_mark_refresh() {
        $key = 'ai4d_topics_similar_refresh_at';
        delete_option( $key );
        $this->set( array( 'similar_same_show' => true ) );
        $this->assertEqualsWithDelta( time(), (int) get_option( $key ), 5 );

        delete_option( $key );
        $this->set( array( 'similar_same_min_percentile' => '95' ) );
        $this->assertEqualsWithDelta( time(), (int) get_option( $key ), 5 );

        foreach ( array( 'similar_same_count' => '3', 'similar_same_header_text' => 'Other header', 'similar_exclude_prefixes' => array( 'Foo' ) ) as $k => $v ) {
            delete_option( $key );
            $this->set( array( $k => $v ) );
            $this->assertFalse( get_option( $key ), $k );
        }
    }

    /** One article sent, no suggestion yet. */
    private function one_suggestion_due( bool $same ): int {
        $this->set( array( 'similar_same_show' => $same ) );
        $a = $this->article();
        $this->mark_sent( $a );
        return $a;
    }

    public function test_similar_budget_same_off_fits() {
        $a = $this->one_suggestion_due( false );
        $r = $this->pass( $this->now - 26 );
        $this->assertSame( array( $a ), $this->similars() );
        $this->assertSame( 'done', $r['status'] );
    }

    public function test_similar_budget_same_on_late() {
        $this->one_suggestion_due( true );
        $r = $this->pass( $this->now - 26 );
        $this->assertSame( array(), $this->similars() );
        $this->assertSame( 'late', $r['status'] );
        $this->assertSame( 1, $r['remaining'] );
    }

    private function two_suggestions_clock_moves( bool $same ): array {
        $this->set( array( 'similar_same_show' => $same ) );
        $a = $this->article( 'Body A.' );
        $b = $this->article( 'Body B.' );
        $this->mark_sent( $a );
        $this->mark_sent( $b );
        $moves = 0;
        $this->similar_answer = function () use ( &$moves ) {
            if ( $moves < 2 ) {
                $this->now += 26;
                $moves++;
            }
            return $this->similar_ok();
        };
        return $this->pass();
    }

    public function test_similar_budget_per_article_same_off() {
        $this->two_suggestions_clock_moves( false );
        $this->assertCount( 2, $this->similars() );
    }

    public function test_similar_budget_per_article_same_on() {
        $r = $this->two_suggestions_clock_moves( true );
        $this->assertCount( 1, $this->similars() );
        $this->assertSame( 'more', $r['status'] );
        $this->assertSame( 1, $r['remaining'] );
    }

    public function test_status_change_marks_refresh_when_same_on() {
        $key = 'ai4d_topics_similar_refresh_at';
        $this->set( array( 'similar_same_show' => true ) );
        $a    = $this->article();
        $post = get_post( $a );
        $urls = array();
        add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$urls ) {
            $urls[] = $url;
            return new WP_Error( 'http_request_failed', 'recorded' );
        }, 1, 3 );
        $runner = $this->runner();

        $cases = array(
            array( 'draft', 'publish', true ),
            array( 'publish', 'draft', true ),
            array( 'publish', 'publish', false ),
        );
        foreach ( $cases as $c ) {
            delete_option( $key );
            $runner->on_transition_post_status( $c[0], $c[1], $post );
            if ( $c[2] ) {
                $this->assertEqualsWithDelta( time(), (int) get_option( $key ), 5, "$c[1]>$c[0]" );
            } else {
                $this->assertFalse( get_option( $key ), "$c[1]>$c[0]" );
            }
        }

        $this->set( array( 'similar_same_show' => false ) );
        delete_option( $key );
        $runner->on_transition_post_status( 'draft', 'publish', $post );
        $this->assertFalse( get_option( $key ) );

        $this->set( array( 'similar_same_show' => true ) );
        delete_option( $key );
        $other = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
        delete_option( $key );
        $runner->on_transition_post_status( 'draft', 'publish', get_post( $other ) );
        $this->assertFalse( get_option( $key ) );

        $this->assertSame( array(), $urls );
    }

    public function test_force_delete_marks_refresh_only_for_published_when_same_on() {
        $key = 'ai4d_topics_similar_refresh_at';
        $this->set( array( 'similar_same_show' => true ) );
        $pub   = $this->article();
        $draft = self::factory()->post->create( array( 'post_type' => 'post', 'post_status' => 'draft' ) );
        $urls  = array();
        add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$urls ) {
            $urls[] = $url;
            return new WP_Error( 'http_request_failed', 'recorded' );
        }, 1, 3 );
        $runner = $this->runner();

        delete_option( $key );
        $runner->on_deleted_post( $pub, get_post( $pub ) );
        $this->assertEqualsWithDelta( time(), (int) get_option( $key ), 5 );

        delete_option( $key );
        $runner->on_deleted_post( $draft, get_post( $draft ) );
        $this->assertFalse( get_option( $key ) );

        $this->set( array( 'similar_same_show' => false ) );
        delete_option( $key );
        $runner->on_deleted_post( $pub, get_post( $pub ) );
        $this->assertFalse( get_option( $key ) );

        $this->assertSame( array(), $urls );
    }

    // ------------------------------------------------- consultation structure

    /** A published top-level page (the consultation parent once set()). */
    private function parent_page(): int {
        return (int) self::factory()->post->create( array(
            'post_type'   => 'page',
            'post_status' => 'publish',
            'post_title'  => 'Deliberations',
        ) );
    }

    private function child_page( int $parent, string $status = 'publish', array $extra = array() ): int {
        return (int) self::factory()->post->create( array_merge( array(
            'post_type'    => 'page',
            'post_status'  => $status,
            'post_parent'  => $parent,
            'post_title'   => 'Consultation page',
            'post_content' => 'Consultation page body.',
        ), $extra ) );
    }

    /** No members() lookup ran since the last reset() (plan decision 5). */
    private function assert_no_lookup( string $msg ): void {
        $memo = new ReflectionProperty( 'AI4D_Topics_Consultations', 'memo' );
        $memo->setAccessible( true );
        $this->assertNull( $memo->getValue(), $msg . ': no consultation lookup' );
    }

    /** Before an act: no runner event, no memo, no refresh marker, no recorded HTTP. */
    private function prepare(): void {
        $this->clear_runner();
        AI4D_Topics_Consultations::reset();
        delete_option( 'ai4d_topics_similar_refresh_at' );
        $this->calls = array();
    }

    /** One runner event at about +300 s, and no HTTP, no lookup, no refresh marker. */
    private function assert_structure_pass( string $msg ): void {
        $events = $this->events();
        $this->assertCount( 1, $events, $msg );
        $this->assertEqualsWithDelta( time() + 300, $events[0], 5, $msg );
        $this->assertSame( array(), $this->calls, $msg . ': no HTTP' );
        $this->assert_no_lookup( $msg );
        $this->assertFalse( get_option( 'ai4d_topics_similar_refresh_at' ), $msg . ': no refresh marker' );
    }

    public function test_child_page_changes_schedule_delayed_pass() {
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $child = $this->child_page( $parent );

        $this->prepare();
        wp_update_post( array( 'ID' => $child, 'post_content' => 'Edited body.' ) );
        $this->assert_structure_pass( 'edit' );

        $this->prepare();
        wp_update_post( array( 'ID' => $child, 'post_status' => 'draft' ) );
        $this->assert_structure_pass( 'publish > draft' );

        $this->prepare();
        wp_update_post( array( 'ID' => $child, 'post_status' => 'publish' ) );
        $this->assert_structure_pass( 'draft > publish' );

        $this->prepare();
        wp_trash_post( $child );
        $this->assert_structure_pass( 'trash' );

        $this->prepare();
        wp_untrash_post( $child );
        $this->assert_structure_pass( 'untrash' );

        $this->prepare();
        wp_delete_post( $child, true );
        $this->assert_structure_pass( 'force delete' );
        $this->assertNull( get_post( $child ) );
    }

    public function test_future_child_page_published_schedules() {
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $child = $this->child_page( $parent, 'future', array( 'post_date' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
        $this->assertSame( 'future', get_post_status( $child ) );

        $this->prepare();
        wp_publish_post( $child );

        $this->assertSame( 'publish', get_post_status( $child ) );
        $this->assert_structure_pass( 'future > publish' );
    }

    public function test_move_out_and_in_schedule() {
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $child = $this->child_page( $parent );
        $top   = $this->child_page( 0 );

        $this->prepare();
        wp_update_post( array( 'ID' => $child, 'post_parent' => 0 ) );
        $this->assertSame( 0, (int) get_post( $child )->post_parent );
        $this->assert_structure_pass( 'move out' );

        $this->prepare();
        wp_update_post( array( 'ID' => $top, 'post_parent' => $parent ) );
        $this->assertSame( $parent, (int) get_post( $top )->post_parent );
        $this->assert_structure_pass( 'move in' );
    }

    public function test_move_between_unrelated_parents_schedules_nothing() {
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $a     = $this->child_page( 0 );
        $b     = $this->child_page( 0 );
        $page  = $this->child_page( $a );
        $other = $this->child_page( 0 );

        $this->prepare();
        wp_update_post( array( 'ID' => $page, 'post_parent' => $b ) );
        $this->assertSame( $b, (int) get_post( $page )->post_parent );
        $this->assertSame( array(), $this->events(), 'move from A to B' );

        $this->prepare();
        wp_update_post( array( 'ID' => $other, 'post_content' => 'Edited body.' ) );
        $this->assertSame( array(), $this->events(), 'unrelated top-level page' );
        $this->assertSame( array(), $this->calls );
        $this->assert_no_lookup( 'unrelated' );
    }

    public function test_parent_page_changes_schedule() {
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $this->child_page( $parent );
        $this->prepare();
        wp_trash_post( $parent );
        $this->assert_structure_pass( 'parent trashed' );

        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $this->child_page( $parent );
        $this->prepare();
        wp_update_post( array( 'ID' => $parent, 'post_status' => 'draft' ) );
        $this->assert_structure_pass( 'parent set to draft' );

        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $child = $this->child_page( $parent );
        $this->prepare();
        wp_delete_post( $parent, true );
        $this->assert_structure_pass( 'parent force-deleted' );
        // WordPress moves the children up to the deleted page's parent (the top level).
        $this->assertSame( 0, (int) get_post( $child )->post_parent );
    }

    public function test_synced_pattern_schedules_without_parent() {
        $this->assertSame( 0, (int) ( AI4D_Topics_Settings::get_all()['consultation_parent_page'] ?? 0 ) );

        $this->prepare();
        $pattern = wp_insert_post( array( 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Pattern', 'post_content' => 'Pattern body.' ) );
        $this->assertIsInt( $pattern );
        $this->assert_structure_pass( 'pattern inserted' );

        $this->prepare();
        wp_update_post( array( 'ID' => $pattern, 'post_content' => 'Pattern body, edited.' ) );
        $this->assert_structure_pass( 'pattern updated' );

        $this->prepare();
        wp_trash_post( $pattern );
        $this->assert_structure_pass( 'pattern trashed' );

        $this->prepare();
        wp_delete_post( $pattern, true );
        $this->assert_structure_pass( 'pattern force-deleted' );
    }

    public function test_structure_change_keeps_earlier_event() {
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $child = $this->child_page( $parent );
        $this->prepare();
        AI4D_Topics_Runner::schedule( 0 );
        $before = $this->events();
        $this->assertCount( 1, $before );
        $this->assertLessThanOrEqual( time(), $before[0] );

        wp_update_post( array( 'ID' => $child, 'post_content' => 'Edited body.' ) );

        $this->assertSame( $before, $this->events() );
    }

    public function test_structure_paths_with_same_switch_on() {
        $this->set( array( 'similar_same_show' => true ) );
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $child = $this->child_page( $parent );

        $this->prepare();
        wp_update_post( array( 'ID' => $child, 'post_content' => 'Edited body.' ) );
        $this->assert_structure_pass( 'child edited' );

        $this->prepare();
        wp_update_post( array( 'ID' => $child, 'post_parent' => 0 ) );
        $this->assert_structure_pass( 'move out' );

        $this->prepare();
        wp_trash_post( $parent );
        $this->assert_structure_pass( 'parent trashed' );

        $this->prepare();
        wp_insert_post( array( 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Pattern', 'post_content' => 'Pattern body.' ) );
        $this->assert_structure_pass( 'pattern saved' );
    }

    public function test_structure_needs_active_runner() {
        $this->settings( array( 'background_post_types' => array() ) );
        $this->assertFalse( AI4D_Topics_Settings::runner_active() );
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $child = $this->child_page( $parent );

        $this->prepare();
        wp_update_post( array( 'ID' => $child, 'post_content' => 'Edited body.' ) );

        $this->assertSame( array(), $this->events() );
    }

    public function test_post_updated_throw_never_escapes() {
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $child = $this->child_page( $parent );
        $this->prepare();
        AI4D_Topics_Log::clear();

        $broken = false;
        add_action( 'post_updated', function () use ( &$broken ) {
            $broken = true;
        }, 9 );
        add_action( 'post_updated', function () use ( &$broken ) {
            $broken = false;
        }, 11 );
        add_filter( 'pre_option_ai4d_topics_settings', function ( $pre ) use ( &$broken ) {
            if ( $broken ) {
                throw new RuntimeException( 'settings broken' );
            }
            return $pre;
        } );

        $result = wp_update_post( array( 'ID' => $child, 'post_content' => 'Edited body.' ) );

        $this->assertSame( $child, $result );
        $this->assertSame( 'Edited body.', get_post( $child )->post_content );
        $found = false;
        foreach ( $this->log_rows( 'runner_error' ) as $row ) {
            if ( strpos( $row['message'], 'runner structure trigger failed' ) !== false && strpos( $row['message'], 'settings broken' ) !== false ) {
                $found = true;
            }
        }
        $this->assertTrue( $found, 'a runner_error row names the structure trigger and the cause' );
    }

    public function test_article_triggers_still_immediate() {
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $this->prepare();

        $this->article();

        $events = $this->events();
        $this->assertCount( 1, $events );
        $this->assertEqualsWithDelta( time(), $events[0], 5 );
    }

    // ------------------------------------------- consultation pages, end to end

    /**
     * Inline `post` articles A, M, B in one tag (loop order B, M, A), an
     * unrelated U, the parent page and its child P listing the tag; all four
     * articles sent as they are now. The parent setting is not set yet.
     *
     * @return array{parent: int, p: int, a: int, m: int, b: int, u: int}
     */
    private function pages_fixture( bool $send_groups ): array {
        $this->settings( array( 'send_groups' => $send_groups, 'consultation_tag' => 'deliberation' ) );
        $t  = (int) self::factory()->tag->create( array( 'name' => 'e2e-consultation' ) );
        $mk = function ( string $title, string $date, array $tags ) {
            $id = (int) self::factory()->post->create( array(
                'post_type'    => 'post',
                'post_status'  => 'publish',
                'post_title'   => $title,
                'post_content' => $title . ' body.',
                'post_date'    => $date,
            ) );
            if ( $tags ) {
                wp_set_object_terms( $id, $tags, 'post_tag' );
            }
            return $id;
        };
        $a = $mk( 'Article A', '2024-01-01 10:00:00', array( $t ) );
        $m = $mk( 'Article M', '2024-02-01 10:00:00', array( $t ) );
        $b = $mk( 'Article B', '2024-03-01 10:00:00', array( $t ) );
        $u = $mk( 'Article U', '2024-04-01 10:00:00', array() );

        $parent = $this->parent_page();
        $loop   = '<!-- wp:query ' . wp_json_encode( array( 'query' => array( 'postType' => 'post', 'perPage' => 10, 'taxQuery' => array( 'post_tag' => array( $t ) ) ) ) ) . ' -->'
            . '<div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div>'
            . '<!-- /wp:query -->';
        $p = $this->child_page( $parent, 'publish', array( 'post_content' => $loop ) );

        AI4D_Topics_Consultations::reset();
        foreach ( array( $a, $m, $b, $u ) as $id ) {
            $this->mark_sent( $id );
        }
        AI4D_Topics_Consultations::reset();
        $this->assertSame( array(), $this->runner()->scan()['out_of_date'], 'all sent before the parent is set' );
        $this->prepare();

        return array( 'parent' => $parent, 'p' => $p, 'a' => $a, 'm' => $m, 'b' => $b, 'u' => $u );
    }

    /** Extract bodies as sent, recorded ahead of the class stub (which still answers). */
    private function record_extract_bodies( array &$bodies ): void {
        add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$bodies ) {
            if ( strpos( (string) $url, '/extract' ) !== false ) {
                $body     = json_decode( (string) ( $args['body'] ?? '' ), true );
                $bodies[] = is_array( $body['input'] ?? null ) ? $body['input'] : $body;
            }
            return $pre;
        }, 1, 3 );
    }

    public function test_setting_parent_resends_only_members() {
        $f      = $this->pages_fixture( true );
        $bodies = array();
        $this->record_extract_bodies( $bodies );

        $this->set( array( 'consultation_parent_page' => $f['parent'] ) );
        AI4D_Topics_Consultations::reset();

        $due = $this->runner()->scan()['out_of_date'];
        sort( $due );
        $want = array( $f['a'], $f['m'], $f['b'] );
        sort( $want );
        $this->assertSame( $want, $due );

        $this->pass();

        $sent = $this->extracts();
        sort( $sent );
        $this->assertSame( $want, $sent );
        $this->assertCount( 3, $bodies );
        foreach ( $bodies as $body ) {
            $this->assertSame( (string) $f['p'], $body['group'] ?? null, 'article ' . ( $body['article_id'] ?? '?' ) );
        }
        $this->assertSame( (string) $f['p'], get_post_meta( $f['a'], '_ai4d_group', true ) );
    }

    public function test_resent_member_shows_same_section() {
        $f = $this->pages_fixture( true );
        $this->set( array( 'similar_show' => true, 'similar_same_show' => true ) );
        $this->prepare();
        $b                    = $f['b'];
        $p                    = (string) $f['p'];
        $this->similar_answer = function () use ( $b, $p ) {
            return $this->response( 200, array(
                'results'   => array( array( 'article_id' => $b, 'score' => 0.9, 'group' => $p ) ),
                'profile'   => 'p',
                'threshold' => 0.8,
            ) );
        };

        $this->set( array( 'consultation_parent_page' => $f['parent'] ) );
        AI4D_Topics_Consultations::reset();
        for ( $i = 0; $i < 5 && ! in_array( $f['a'], $this->similars(), true ); $i++ ) {
            $this->pass();
        }
        $this->assertContains( $f['a'], $this->similars() );

        $html = ( new AI4D_Topics_Renderer() )->build_similar_html( get_post( $f['a'] ), AI4D_Topics_Settings::get_all() );
        $this->assertStringContainsString( 'ai4d-similar-same', $html );
        $this->assertStringContainsString( get_permalink( $b ), $html );

        $this->set( array( 'similar_show' => false ) );
        $this->assertSame( '', ( new AI4D_Topics_Renderer() )->build_similar_html( get_post( $f['a'] ), AI4D_Topics_Settings::get_all() ) );
    }

    public function test_setting_parent_with_send_groups_off_resends_nothing() {
        $f = $this->pages_fixture( false );
        $this->assertTrue( AI4D_Topics_Settings::runner_active() );

        $this->set( array( 'consultation_parent_page' => $f['parent'] ) );
        AI4D_Topics_Consultations::reset();

        $this->assertSame( array(), $this->runner()->scan()['out_of_date'] );
        $this->pass();
        $this->assertSame( array(), $this->extracts() );
    }

    // -------------------------------------------------------------- read-only

    public function test_pass_writes_no_posts() {
        $this->articles( 2 );
        $fired = 0;
        foreach ( array( 'pre_post_update', 'set_object_terms', 'save_post', 'wp_insert_post' ) as $hook ) {
            add_action( $hook, function () use ( &$fired ) {
                $fired++;
            } );
        }

        $r = $this->pass();

        $this->assertSame( 2, $r['sent'] );
        $this->assertSame( 2, $r['refreshed'] );
        $this->assertSame( 0, $fired );
    }

    // ---------------------------------------------------------------- logging

    public function test_one_summary_row_per_pass() {
        $this->articles( 3 );

        $this->pass();

        $rows = $this->log_rows();
        $this->assertCount( 1, $rows );
        $this->assertSame( 'runner', $rows[0]['type'] );
        $this->assertSame( 'sent 3, failed 0, skipped 0, suggestions 3', $rows[0]['message'] );

        $this->pass();
        $this->assertCount( 1, $this->log_rows() );
    }

    // ---------------------------------------------------------- Review Focus 3

    public function test_pass_survives_unregistered_background_type() {
        $this->articles( 2 );
        unregister_post_type( 'ogd_article' );

        $scan = $this->runner()->scan();
        $r    = $this->pass();

        $this->assertSame( 0, $scan['eligible'] );
        $this->assertSame( array(), $scan['out_of_date'] );
        $this->assertSame( 'done', $r['status'] );
        $this->assertSame( array(), $this->calls );
    }
}
