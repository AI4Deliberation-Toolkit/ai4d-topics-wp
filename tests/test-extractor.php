<?php
class Test_Extractor extends AI4D_Topics_Test_Case {

    public function setUp(): void {
        parent::setUp();
        update_option( 'ai4d_topics_settings', array(
            'backend_url'      => 'https://api.example.com',
            'post_type'        => 'post',
            'include_tag'      => '',
            'exclude_tags'     => array( 'deliberation' ),
            'allowed_statuses' => array( 'publish' ),
            'allowed_authors'  => array(),
            'dry_run'          => false,
        ) );
    }

    public function tearDown(): void {
        remove_all_filters( 'pre_http_request' );
        delete_option( 'ai4d_topics_settings' );
        delete_transient( 'ai4d_topics_taxonomy' );
        delete_option( 'ai4d_topics_taxonomy_stale' );
        delete_transient( 'ai4d_topics_toolkit_down' );
        unregister_post_type( 'ogd_article' );
        $_REQUEST = array();
        wp_set_current_user( 0 );
        unset( $GLOBALS['post'] );
        parent::tearDown();
    }

    const EXTRACT_URL = 'https://api.example.com/api/topics/extract-conversation?include_labels=true';

    /** Merge keys into the stored settings. */
    private function set( array $extra ): void {
        update_option( 'ai4d_topics_settings', array_merge( get_option( 'ai4d_topics_settings' ), $extra ) );
    }

    /** The plugin's own save hook, as the plugin registers it. */
    private function hook(): void {
        add_action( 'transition_post_status', array( ai4d_topics_extractor(), 'on_transition_post_status' ), 10, 3 );
    }

    /** A direct-mode extract answer with one topic. */
    private function ok_response(): array {
        return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => wp_json_encode( array(
            'normalized'       => array( array( 'topic_id' => 'waste', 'score' => 3.0, 'parent' => 'env', 'label' => 'L' ) ),
            'taxonomy_version' => 'v',
        ) ) );
    }

    /**
     * A pre_http_request stub that records every URL (and the request body)
     * and answers the extract URL with $answer; anything else gets a WP_Error.
     */
    private function record( array &$calls, $answer ): void {
        add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$calls, $answer ) {
            $calls[] = array( 'url' => $url, 'body' => $args['body'] ?? null );
            if ( $url === self::EXTRACT_URL ) {
                return is_callable( $answer ) ? $answer() : $answer;
            }
            return new WP_Error( 'http_request_failed', 'recorded' );
        }, 10, 3 );
    }

    private function existing_topics(): string {
        return wp_json_encode( array( array( 'slug' => 'previous-topic', 'score' => 0.9, 'kind' => 'parent' ) ) );
    }

    private function loop_markup( array $tag_ids ): string {
        $query = array( 'postType' => 'post', 'perPage' => 10, 'taxQuery' => array( 'post_tag' => $tag_ids ) );
        return '<!-- wp:query ' . wp_json_encode( array( 'query' => $query ) ) . ' -->'
            . '<div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div>'
            . '<!-- /wp:query -->';
    }

    /** A post-based consultation whose Query Loop lists posts tagged with $tag_ids. */
    private function consultation( array $tag_ids ): int {
        $id = $this->factory->post->create( array(
            'post_status'  => 'publish',
            'post_title'   => 'Consultation',
            'post_content' => $this->loop_markup( $tag_ids ),
        ) );
        wp_set_object_terms( $id, array( 'deliberation' ), 'post_tag' );
        return $id;
    }

    private function tag( string $name ): int {
        return (int) $this->factory->tag->create( array( 'name' => $name ) );
    }

    private function article( array $tag_ids = array(), array $extra = array() ): int {
        $id = $this->factory->post->create( array_merge( array( 'post_status' => 'publish', 'post_content' => 'Article body.' ), $extra ) );
        if ( $tag_ids ) {
            wp_set_object_terms( $id, $tag_ids, 'post_tag' );
        }
        return $id;
    }

    /** Gateway envelope around a tool's output. */
    private function envelope( array $output ) {
        return wp_json_encode( array( 'output' => $output, 'metadata' => array( 'request_id' => 'r-1', 'tool_id' => 'topic-toolkit' ) ) );
    }

    public function test_matches_publish_post_without_excluded_tags() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_type' => 'post' ) );
        $this->assertNull( ( new AI4D_Topics_Extractor() )->should_process( $post_id ) );
    }

    public function test_excludes_when_post_type_mismatch() {
        update_option( 'ai4d_topics_settings', array_merge(
            get_option( 'ai4d_topics_settings' ),
            array( 'post_type' => 'article' )
        ) );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_type' => 'post' ) );
        $this->assertEquals( 'post_type_mismatch', ( new AI4D_Topics_Extractor() )->should_process( $post_id ) );
    }

    public function test_excludes_when_status_not_allowed() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'draft', 'post_type' => 'post' ) );
        $this->assertEquals( 'post_status_not_allowed', ( new AI4D_Topics_Extractor() )->should_process( $post_id ) );
    }

    public function test_excludes_when_post_has_excluded_tag() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_type' => 'post' ) );
        wp_set_post_tags( $post_id, array( 'deliberation' ) );
        $this->assertEquals( 'excluded_tag_matched', ( new AI4D_Topics_Extractor() )->should_process( $post_id ) );
    }

    public function test_excludes_when_post_matches_any_of_multiple_exclude_tags() {
        update_option( 'ai4d_topics_settings', array_merge(
            get_option( 'ai4d_topics_settings' ),
            array( 'exclude_tags' => array( 'deliberation', 'draft-notice' ) )
        ) );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_type' => 'post' ) );
        wp_set_post_tags( $post_id, array( 'draft-notice' ) );
        $this->assertEquals( 'excluded_tag_matched', ( new AI4D_Topics_Extractor() )->should_process( $post_id ) );
    }

    public function test_excludes_when_include_tag_set_and_post_lacks_it() {
        update_option( 'ai4d_topics_settings', array_merge(
            get_option( 'ai4d_topics_settings' ),
            array( 'include_tag' => 'article' )
        ) );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        wp_set_post_tags( $post_id, array( 'other' ) );
        $this->assertEquals( 'include_tag_missing', ( new AI4D_Topics_Extractor() )->should_process( $post_id ) );
    }

    public function test_matches_when_include_tag_set_and_post_has_it() {
        update_option( 'ai4d_topics_settings', array_merge(
            get_option( 'ai4d_topics_settings' ),
            array( 'include_tag' => 'article' )
        ) );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        wp_set_post_tags( $post_id, array( 'article' ) );
        $this->assertNull( ( new AI4D_Topics_Extractor() )->should_process( $post_id ) );
    }

    public function test_exclude_tags_take_precedence_over_include_tag() {
        update_option( 'ai4d_topics_settings', array_merge(
            get_option( 'ai4d_topics_settings' ),
            array( 'include_tag' => 'article' )
        ) );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        wp_set_post_tags( $post_id, array( 'article', 'deliberation' ) );
        $this->assertEquals( 'excluded_tag_matched', ( new AI4D_Topics_Extractor() )->should_process( $post_id ) );
    }

    public function test_excludes_when_allowed_authors_set_and_post_author_not_in_list() {
        $author_a = $this->factory->user->create();
        $author_b = $this->factory->user->create();
        update_option( 'ai4d_topics_settings', array_merge(
            get_option( 'ai4d_topics_settings' ),
            array( 'allowed_authors' => array( $author_a ) )
        ) );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_author' => $author_b ) );
        $this->assertEquals( 'author_not_allowed', ( new AI4D_Topics_Extractor() )->should_process( $post_id ) );
    }

    public function test_excludes_when_post_does_not_exist() {
        $this->assertEquals( 'post_not_found', ( new AI4D_Topics_Extractor() )->should_process( 999999 ) );
    }

    public function test_should_process_accepts_gateway_only_configuration() {
        update_option( 'ai4d_topics_settings', array( 'connection_mode' => 'gateway', 'gateway_url' => 'https://gw.example.com', 'gateway_key' => 'gk-1' ) );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_type' => 'post' ) );
        $this->assertNull( ( new AI4D_Topics_Extractor() )->should_process( $post_id ) );
    }

    public function test_should_process_reports_gateway_not_configured() {
        update_option( 'ai4d_topics_settings', array( 'connection_mode' => 'gateway', 'backend_url' => 'https://tk.example.com', 'gateway_url' => 'https://gw.example.com' ) );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_type' => 'post' ) );
        $this->assertSame( 'gateway_not_configured', ( new AI4D_Topics_Extractor() )->should_process( $post_id ) );
    }

    public function test_excludes_when_backend_url_not_configured() {
        update_option( 'ai4d_topics_settings', array_merge(
            get_option( 'ai4d_topics_settings' ),
            array( 'backend_url' => '' )
        ) );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $this->assertEquals( 'backend_url_not_configured', ( new AI4D_Topics_Extractor() )->should_process( $post_id ) );
    }

    public function test_gateway_only_configuration_extracts_and_renders() {
        update_option( 'ai4d_topics_settings', array( 'connection_mode' => 'gateway', 'gateway_url' => 'https://gw.example.com', 'gateway_key' => 'gk-test' ) );
        // Route by URL: the extraction, then the topic list (run() warms the cache).
        add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
            if ( $url === 'https://gw.example.com/api/v1/tools/topic-toolkit/extract' ) {
                return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => $this->envelope( array(
                    'normalized'       => array(
                        array( 'topic_id' => 'waste-management', 'score' => 3.0, 'parent' => 'environment', 'label' => 'Διαχείριση αποβλήτων' ),
                    ),
                    'taxonomy_version' => 'v',
                ) ) );
            }
            if ( $url === 'https://gw.example.com/api/v1/tools/topic-toolkit/taxonomy?language=el' ) {
                return array( 'response' => array( 'code' => 200 ), 'headers' => array( 'etag' => '"v-el"' ), 'body' => $this->envelope( array(
                    'version'   => 'v',
                    'language'  => 'el',
                    'parents'   => array( 'environment' => 'Περιβάλλον' ),
                    'leaves'    => array( 'waste-management' => 'Διαχείριση αποβλήτων' ),
                    'hierarchy' => array( 'waste-management' => 'environment' ),
                ) ) );
            }
            return new WP_Error( 'unexpected_url', $url );
        }, 10, 3 );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_content' => 'Άρθρο για τα απόβλητα.' ) );

        ( new AI4D_Topics_Extractor() )->run( $post_id );

        $this->assertSame( '', get_post_meta( $post_id, '_ai4d_extraction_error', true ) );
        $stored = json_decode( get_post_meta( $post_id, '_ai4d_topics', true ), true );
        $this->assertContains( 'waste-management', array_column( $stored, 'slug' ) );

        $this->go_to( get_permalink( $post_id ) );
        $GLOBALS['wp_query']->the_post();
        $html = ( new AI4D_Topics_Renderer() )->filter_content( '<p>Article body.</p>' );
        $this->assertStringContainsString( 'Διαχείριση αποβλήτων', $html );
    }

    public function test_successful_extract_schedules_refresh_not_fetch() {
        update_option( 'ai4d_topics_settings', array( 'connection_mode' => 'gateway', 'gateway_url' => 'https://gw.example.com', 'gateway_key' => 'gk-test' ) );
        $urls = array();
        add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$urls ) {
            $urls[] = $url;
            if ( $url === 'https://gw.example.com/api/v1/tools/topic-toolkit/extract' ) {
                return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => $this->envelope( array(
                    'normalized'       => array( array( 'topic_id' => 'waste-management', 'score' => 3.0, 'parent' => 'environment', 'label' => 'X' ) ),
                    'taxonomy_version' => 'v',
                ) ) );
            }
            return new WP_Error( 'http_request_failed', 'recorded' );
        }, 10, 3 );
        wp_clear_scheduled_hook( 'ai4d_topics_taxonomy_refresh' );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_content' => 'Άρθρο.' ) );

        ( new AI4D_Topics_Extractor() )->run( $post_id );

        $this->assertSame( array( 'https://gw.example.com/api/v1/tools/topic-toolkit/extract' ), $urls );
        $this->assertNotFalse( wp_next_scheduled( 'ai4d_topics_taxonomy_refresh' ) );
    }

    public function test_gateway_failure_is_stored_with_gateway_code_and_no_key() {
        update_option( 'ai4d_topics_settings', array( 'connection_mode' => 'gateway', 'gateway_url' => 'https://gw.example.com', 'gateway_key' => 'gk-test' ) );
        add_filter( 'pre_http_request', function () {
            return array( 'response' => array( 'code' => 504 ), 'headers' => array(),
                'body' => wp_json_encode( array( 'error' => array( 'source' => 'gateway', 'code' => 'TOOL_TIMEOUT', 'message' => 'm' ) ) ) );
        } );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );

        AI4D_Topics_Log::clear();
        ( new AI4D_Topics_Extractor() )->run( $post_id );

        $this->assertSame( 'gateway_TOOL_TIMEOUT', get_post_meta( $post_id, '_ai4d_extraction_error', true ) );
        $last = AI4D_Topics_Log::get_all()[0];  // newest first
        $this->assertSame( 'failure', $last['type'] );
        $this->assertStringContainsString( 'gateway_TOOL_TIMEOUT', $last['message'] );
        $this->assertStringNotContainsString( 'gk-test', $last['message'] );
    }

    public function test_run_writes_meta_on_success() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_content' => 'Some article body.' ) );
        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->method( 'extract' )->willReturn( array(
            'topics' => array(
                array( 'slug' => 'environment', 'score' => 0.87, 'kind' => 'parent' ),
            ),
            'taxonomy_version' => '2026-05-21-1',
            'error'            => null,
        ) );

        ( new AI4D_Topics_Extractor( $client ) )->run( $post_id );

        $stored = json_decode( get_post_meta( $post_id, '_ai4d_topics', true ), true );
        $this->assertCount( 1, $stored );
        $this->assertEquals( 'environment', $stored[0]['slug'] );
        $this->assertEquals( '2026-05-21-1', get_post_meta( $post_id, '_ai4d_taxonomy_version', true ) );
        $this->assertIsNumeric( get_post_meta( $post_id, '_ai4d_extracted_at', true ) );
        $this->assertEmpty( get_post_meta( $post_id, '_ai4d_extraction_error', true ) );
    }

    public function test_run_appends_success_log_event() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->method( 'extract' )->willReturn( array(
            'topics' => array(), 'taxonomy_version' => 'v1', 'error' => null,
        ) );

        AI4D_Topics_Log::clear();
        ( new AI4D_Topics_Extractor( $client ) )->run( $post_id );

        $events = AI4D_Topics_Log::get_all();
        $this->assertEquals( 'success', $events[0]['type'] );
        $this->assertEquals( $post_id, $events[0]['post_id'] );
    }

    public function test_run_writes_error_meta_on_api_failure() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->method( 'extract' )->willReturn( array(
            'topics' => array(), 'taxonomy_version' => null, 'error' => 'backend_500',
        ) );

        ( new AI4D_Topics_Extractor( $client ) )->run( $post_id );

        $this->assertEquals( 'backend_500', get_post_meta( $post_id, '_ai4d_extraction_error', true ) );
        $this->assertEmpty( get_post_meta( $post_id, '_ai4d_topics', true ) );
    }

    public function test_run_appends_failure_log_event_on_error() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->method( 'extract' )->willReturn( array(
            'topics' => array(), 'taxonomy_version' => null, 'error' => 'http_request_failed',
        ) );

        AI4D_Topics_Log::clear();
        ( new AI4D_Topics_Extractor( $client ) )->run( $post_id );

        $events = AI4D_Topics_Log::get_all();
        $this->assertEquals( 'failure', $events[0]['type'] );
    }

    public function test_run_clears_prior_error_on_success() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        update_post_meta( $post_id, '_ai4d_extraction_error', 'backend_500' );

        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->method( 'extract' )->willReturn( array(
            'topics' => array(), 'taxonomy_version' => 'v1', 'error' => null,
        ) );

        ( new AI4D_Topics_Extractor( $client ) )->run( $post_id );

        $this->assertEmpty( get_post_meta( $post_id, '_ai4d_extraction_error', true ) );
    }

    public function test_run_strips_tags_and_shortcodes_before_sending() {
        add_shortcode( 'shortcode_thing', '__return_empty_string' );
        $post_id = $this->factory->post->create( array(
            'post_status'  => 'publish',
            'post_content' => '<p>Hello <strong>world</strong>.</p>[shortcode_thing]Some text.[/shortcode_thing]',
        ) );

        $captured = null;
        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->expects( $this->once() )
            ->method( 'extract' )
            ->with( $post_id, $this->callback( function ( $body ) use ( &$captured ) {
                $captured = $body;
                return true;
            } ) )
            ->willReturn( array( 'topics' => array(), 'taxonomy_version' => 'v1', 'error' => null ) );

        ( new AI4D_Topics_Extractor( $client ) )->run( $post_id );

        $this->assertStringNotContainsString( '<p>', $captured );
        $this->assertStringNotContainsString( '[shortcode_thing]', $captured );
        $this->assertStringContainsString( 'Hello world', $captured );
    }

    public function test_run_skips_when_not_matching() {
        update_option( 'ai4d_topics_settings', array_merge(
            get_option( 'ai4d_topics_settings' ),
            array( 'post_type' => 'article' )
        ) );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_type' => 'post' ) );

        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->expects( $this->never() )->method( 'extract' );

        ( new AI4D_Topics_Extractor( $client ) )->run( $post_id );

        $this->assertEmpty( get_post_meta( $post_id, '_ai4d_topics', true ) );
    }

    public function test_dry_run_does_not_call_api_or_write_meta() {
        update_option( 'ai4d_topics_settings', array_merge(
            get_option( 'ai4d_topics_settings' ),
            array( 'dry_run' => true )
        ) );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );

        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->expects( $this->never() )->method( 'extract' );

        AI4D_Topics_Log::clear();
        ( new AI4D_Topics_Extractor( $client ) )->run( $post_id );

        $this->assertEmpty( get_post_meta( $post_id, '_ai4d_topics', true ) );
        $events = AI4D_Topics_Log::get_all();
        $this->assertEquals( 'dry_run', $events[0]['type'] );
    }

    public function test_run_does_not_write_taxonomy_version_when_null() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->method( 'extract' )->willReturn( array(
            'topics' => array(), 'taxonomy_version' => null, 'error' => null,
        ) );

        ( new AI4D_Topics_Extractor( $client ) )->run( $post_id );

        $this->assertEmpty( get_post_meta( $post_id, '_ai4d_taxonomy_version', true ) );
    }

    public function test_run_preserves_existing_topics_on_api_failure() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $existing = wp_json_encode( array(
            array( 'slug' => 'previous-topic', 'score' => 0.9, 'kind' => 'parent' ),
        ) );
        update_post_meta( $post_id, '_ai4d_topics', $existing );

        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->method( 'extract' )->willReturn( array(
            'topics' => array(), 'taxonomy_version' => null, 'error' => 'backend_500',
        ) );

        ( new AI4D_Topics_Extractor( $client ) )->run( $post_id );

        $this->assertEquals( $existing, get_post_meta( $post_id, '_ai4d_topics', true ) );
        $this->assertEquals( 'backend_500', get_post_meta( $post_id, '_ai4d_extraction_error', true ) );
    }

    public function test_on_transition_does_nothing_for_non_publish_transition() {
        $post = $this->factory->post->create_and_get( array( 'post_status' => 'draft' ) );
        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->expects( $this->never() )->method( 'extract' );

        ( new AI4D_Topics_Extractor( $client ) )->on_transition_post_status( 'draft', 'auto-draft', $post );
    }

    public function test_on_transition_does_nothing_for_non_wp_post() {
        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->expects( $this->never() )->method( 'extract' );

        // Pass a non-WP_Post value — WP itself can pass null in some edge transitions.
        ( new AI4D_Topics_Extractor( $client ) )->on_transition_post_status( 'publish', 'draft', null );
    }

    public function test_run_preserves_non_ascii_labels_through_meta_storage() {
        // Regression: WP's update_post_meta() calls wp_unslash() on input, which
        // strips JSON escape backslashes. Without wp_slash() on the way in, a label
        // like "Διαφάνεια" (which wp_json_encode escapes to "Δι...") gets
        // stored as the literal text "u0394u03b9..." and renders as garbage. This
        // test asserts the full round-trip preserves the actual characters.
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->method( 'extract' )->willReturn( array(
            'topics' => array(
                array(
                    'slug'   => 'transparency-in-governance',
                    'score'  => 0.87,
                    'kind'   => 'leaf',
                    'parent' => 'governance',
                    'label'  => 'Διαφάνεια στη Διακυβέρνηση',
                ),
            ),
            'taxonomy_version' => 'v1',
            'error'            => null,
        ) );

        ( new AI4D_Topics_Extractor( $client ) )->run( $post_id );

        $stored = json_decode( get_post_meta( $post_id, '_ai4d_topics', true ), true );
        $this->assertCount( 1, $stored );
        $this->assertEquals( 'Διαφάνεια στη Διακυβέρνηση', $stored[0]['label'] );
    }

    public function test_run_writes_skipped_meta_when_gate_rejects() {
        update_option( 'ai4d_topics_settings', array_merge(
            get_option( 'ai4d_topics_settings' ),
            array( 'backend_url' => '' )
        ) );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );

        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->expects( $this->never() )->method( 'extract' );

        ( new AI4D_Topics_Extractor( $client ) )->run( $post_id );

        $this->assertEquals(
            'skipped: backend_url_not_configured',
            get_post_meta( $post_id, '_ai4d_extraction_error', true )
        );
    }

    public function test_run_appends_skipped_log_event_with_reason() {
        update_option( 'ai4d_topics_settings', array_merge(
            get_option( 'ai4d_topics_settings' ),
            array( 'post_type' => 'article' )
        ) );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_type' => 'post' ) );

        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->expects( $this->never() )->method( 'extract' );

        AI4D_Topics_Log::clear();
        ( new AI4D_Topics_Extractor( $client ) )->run( $post_id );

        $events = AI4D_Topics_Log::get_all();
        $this->assertEquals( 'skipped', $events[0]['type'] );
        $this->assertEquals( 'post_type_mismatch', $events[0]['message'] );
        $this->assertEquals( $post_id, $events[0]['post_id'] );
    }

    public function test_run_preserves_existing_topics_on_skip() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $existing = wp_json_encode( array(
            array( 'slug' => 'previous-topic', 'score' => 0.9, 'kind' => 'parent' ),
        ) );
        update_post_meta( $post_id, '_ai4d_topics', $existing );

        // Reconfigure so this same post no longer matches (e.g. tag added later).
        wp_set_post_tags( $post_id, array( 'deliberation' ) );

        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->expects( $this->never() )->method( 'extract' );

        ( new AI4D_Topics_Extractor( $client ) )->run( $post_id );

        $this->assertEquals( $existing, get_post_meta( $post_id, '_ai4d_topics', true ) );
        $this->assertEquals(
            'skipped: excluded_tag_matched',
            get_post_meta( $post_id, '_ai4d_extraction_error', true )
        );
    }

    public function test_on_transition_does_not_log_for_post_type_mismatch() {
        // The publish hook fires for every post type. Without the fast-path filter,
        // every page/CPT publish would burn a log slot with "post_type_mismatch".
        update_option( 'ai4d_topics_settings', array_merge(
            get_option( 'ai4d_topics_settings' ),
            array( 'post_type' => 'article' )
        ) );
        $post = $this->factory->post->create_and_get( array( 'post_status' => 'publish', 'post_type' => 'post' ) );

        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->expects( $this->never() )->method( 'extract' );

        AI4D_Topics_Log::clear();
        ( new AI4D_Topics_Extractor( $client ) )->on_transition_post_status( 'publish', 'draft', $post );

        $this->assertEmpty( AI4D_Topics_Log::get_all() );
        $this->assertEmpty( get_post_meta( $post->ID, '_ai4d_extraction_error', true ) );
    }

    public function test_on_transition_does_log_for_other_skip_reasons() {
        // post_type matches but an excluded tag rejects — admin wants to see this.
        $post = $this->factory->post->create_and_get( array( 'post_status' => 'publish', 'post_type' => 'post' ) );
        wp_set_post_tags( $post->ID, array( 'deliberation' ) );

        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->expects( $this->never() )->method( 'extract' );

        AI4D_Topics_Log::clear();
        ( new AI4D_Topics_Extractor( $client ) )->on_transition_post_status( 'publish', 'draft', $post );

        $events = AI4D_Topics_Log::get_all();
        $this->assertCount( 1, $events );
        $this->assertEquals( 'skipped', $events[0]['type'] );
        $this->assertEquals( 'excluded_tag_matched', $events[0]['message'] );
    }

    public function test_on_transition_calls_run_for_publish_transition() {
        $post = $this->factory->post->create_and_get( array( 'post_status' => 'publish', 'post_content' => 'body' ) );
        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->expects( $this->once() )
            ->method( 'extract' )
            ->with( $post->ID, $this->anything() )
            ->willReturn( array( 'topics' => array(), 'taxonomy_version' => 'v1', 'error' => null ) );

        ( new AI4D_Topics_Extractor( $client ) )->on_transition_post_status( 'publish', 'draft', $post );

        // Confirm meta was written (run() did execute the success path).
        $this->assertNotEmpty( get_post_meta( $post->ID, '_ai4d_topics', true ) );
    }

    // ---- Task 5: failure isolation -------------------------------------------------

    public function test_save_hook_catches_exception_and_records_plugin_error() {
        $id = $this->factory->post->create( array( 'post_status' => 'draft', 'post_content' => 'Body.' ) );
        update_post_meta( $id, '_ai4d_topics', $this->existing_topics() );
        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->method( 'extract' )->willThrowException( new RuntimeException( 'boom' ) );
        add_action( 'transition_post_status', array( new AI4D_Topics_Extractor( $client ), 'on_transition_post_status' ), 10, 3 );
        AI4D_Topics_Log::clear();

        $result = wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ), true );

        $this->assertSame( $id, $result );
        $this->assertSame( 'publish', get_post_status( $id ) );
        $this->assertSame( 'plugin_error', get_post_meta( $id, '_ai4d_extraction_error', true ) );
        $this->assertSame( $this->existing_topics(), get_post_meta( $id, '_ai4d_topics', true ) );
        $this->assertSame( 'failure', AI4D_Topics_Log::get_all()[0]['type'] );
    }

    public function test_save_hook_catches_type_error() {
        $id = $this->factory->post->create( array( 'post_status' => 'draft', 'post_content' => 'Body.' ) );
        update_post_meta( $id, '_ai4d_topics', $this->existing_topics() );
        add_filter( 'pre_http_request', function () {
            throw new TypeError( 'x' );
        } );
        $this->hook();
        AI4D_Topics_Log::clear();

        $result = wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ), true );

        $this->assertSame( $id, $result );
        $this->assertSame( 'publish', get_post_status( $id ) );
        $this->assertSame( 'plugin_error', get_post_meta( $id, '_ai4d_extraction_error', true ) );
        $this->assertSame( $this->existing_topics(), get_post_meta( $id, '_ai4d_topics', true ) );
        $this->assertSame( 'failure', AI4D_Topics_Log::get_all()[0]['type'] );
        // A plugin error is not the toolkit being unavailable.
        $this->assertFalse( AI4D_Topics_Extractor::toolkit_down() );
    }

    // ---- payload and hash -------------------------------------------------------

    public function test_payload_with_switches_off_is_article_only() {
        $tag = $this->tag( 'topic-a' );
        $this->consultation( array( $tag ) );
        $id  = $this->article( array( $tag ), array( 'post_title' => 'A title', 'post_content' => '<p>Hello <b>world</b></p>' ) );
        $calls = array();
        $this->record( $calls, $this->ok_response() );

        $extractor = new AI4D_Topics_Extractor();
        $this->assertSame( array( 'article' => 'Hello world' ), $extractor->payload( get_post( $id ) ) );

        $this->assertSame( 'sent', $extractor->run( $id, 'manual' ) );
        // Byte for byte the v0.1.12 body.
        $this->assertSame( wp_json_encode( array(
            'platform'   => 'wordpress-opengov',
            'article_id' => $id,
            'article'    => 'Hello world',
            'comments'   => array(),
            'language'   => 'el',
        ) ), $calls[0]['body'] );
    }

    public function test_title_trimmed_decoded_and_cut() {
        $this->set( array( 'send_titles' => true ) );
        $post = get_post( $this->article() );
        $extractor = new AI4D_Topics_Extractor();

        $post->post_title = '  A &amp; B <b>x</b> ';
        $this->assertSame( 'A & B x', $extractor->payload( $post )['title'] );

        $post->post_title = str_repeat( 'α', 1200 );
        $title = $extractor->payload( $post )['title'];
        $this->assertSame( 1000, mb_strlen( $title, 'UTF-8' ) );
        $this->assertSame( str_repeat( 'α', 1000 ), $title );

        $post->post_title = '  ';
        $this->assertArrayNotHasKey( 'title', $extractor->payload( $post ) );
    }

    public function test_group_omitted_when_none() {
        $this->set( array( 'send_groups' => true ) );
        $tag = $this->tag( 'topic-a' );
        $c   = $this->consultation( array( $tag ) );
        $in  = $this->article( array( $tag ) );
        $out = $this->article();
        $extractor = new AI4D_Topics_Extractor();

        $this->assertSame( array( 'article' => 'Article body.' ), $extractor->payload( get_post( $out ) ) );
        $this->assertSame( (string) $c, $extractor->payload( get_post( $in ) )['group'] );
    }

    public function test_inline_publish_cost_with_parent_set() {
        $this->set( array( 'send_groups' => true ) );
        $t1     = $this->tag( 'cost-1' );
        $t2     = $this->tag( 'cost-2' );
        $parent = $this->factory->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Deliberations' ) );
        $child1 = $this->factory->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_parent' => $parent, 'post_content' => $this->loop_markup( array( $t1 ) ) ) );
        $this->factory->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_parent' => $parent, 'post_content' => $this->loop_markup( array( $t2 ) ) ) );
        $a1 = $this->article( array( $t1 ), array( 'post_status' => 'draft' ) );
        $a2 = $this->article( array( $t1 ), array( 'post_status' => 'draft' ) );

        $calls = array();
        $this->record( $calls, $this->ok_response() );
        $this->hook();
        $queries = array();
        add_action( 'pre_get_posts', function ( $q ) use ( &$queries ) {
            $queries[] = array( 'post_type' => $q->get( 'post_type' ), 'post_parent' => $q->get( 'post_parent' ) );
        } );

        // Without the parent page.
        $calls   = array();
        $queries = array();
        wp_update_post( array( 'ID' => $a1, 'post_status' => 'publish' ) );
        $base = count( $queries );
        $this->assertSame( array( self::EXTRACT_URL ), array_column( $calls, 'url' ) );

        // With it: +1 child-page query, +1 per child page's Query Loop.
        $this->set( array( 'consultation_parent_page' => $parent ) );
        AI4D_Topics_Consultations::reset();
        $calls   = array();
        $queries = array();
        wp_update_post( array( 'ID' => $a2, 'post_status' => 'publish' ) );
        $with = count( $queries );

        $this->assertSame( $base + 1 + 2, $with );
        $child_queries = array_filter( $queries, function ( $q ) use ( $parent ) {
            return $q['post_type'] === 'page' && (int) $q['post_parent'] === $parent;
        } );
        $this->assertCount( 1, $child_queries, 'child-page lookup memoised once' );
        $this->assertSame( array( self::EXTRACT_URL ), array_column( $calls, 'url' ) );
        $this->assertSame( (string) $child1, json_decode( $calls[0]['body'], true )['group'] );
    }

    public function test_hash_covers_exactly_sent_fields() {
        $id   = $this->article( array(), array( 'post_title' => '' ) );
        $post = get_post( $id );
        $extractor = new AI4D_Topics_Extractor();

        $off = AI4D_Topics_Extractor::payload_hash( $extractor->payload( $post ) );
        $this->assertSame( hash( 'sha256', wp_json_encode( array( 'article' => 'Article body.', 'language' => 'el' ) ) ), $off );

        $this->set( array( 'send_titles' => true ) );
        $this->assertSame( $off, AI4D_Topics_Extractor::payload_hash( $extractor->payload( $post ) ) );

        $post->post_title = 'Now a title';
        $this->assertNotSame( $off, AI4D_Topics_Extractor::payload_hash( $extractor->payload( $post ) ) );

        // Key order does not matter.
        $this->assertSame(
            AI4D_Topics_Extractor::payload_hash( array( 'title' => 't', 'article' => 'a', 'group' => '5' ) ),
            AI4D_Topics_Extractor::payload_hash( array( 'group' => '5', 'article' => 'a', 'title' => 't' ) )
        );
    }

    // ---- eligibility ---------------------------------------------------------------

    public function test_background_type_is_eligible_but_not_extracted_inline() {
        register_post_type( 'ogd_article', array( 'public' => true, 'hierarchical' => true ) );
        $this->set( array( 'background_post_types' => array( 'ogd_article' ) ) );
        $calls = array();
        $this->record( $calls, $this->ok_response() );
        $this->hook();

        $id = $this->factory->post->create( array( 'post_type' => 'ogd_article', 'post_status' => 'publish', 'post_content' => 'Body.' ) );

        $this->assertSame( array(), $calls );
        $this->assertSame( '', get_post_meta( $id, '_ai4d_extraction_error', true ) );
        $this->assertNull( ( new AI4D_Topics_Extractor() )->should_process( $id ) );
    }

    public function test_extra_skips_only_when_runner_active() {
        $calls = array();
        $this->record( $calls, $this->ok_response() );
        $empty = $this->article( array(), array( 'post_content' => '<p> </p>' ) );
        $title = $this->article( array(), array( 'post_title' => 'Γενικές Παρατηρήσεις' ) );
        $this->set( array( 'skip_titles' => array( 'ΓΕΝΙΚΕΣ ΠΑΡΑΤΗΡΗΣΕΙΣ' ) ) );
        $extractor = new AI4D_Topics_Extractor();

        // All switches off: v0.1.12 behaviour, both are extracted.
        $this->assertNull( $extractor->should_process( $empty ) );
        $this->assertNull( $extractor->should_process( $title ) );
        $this->assertSame( 'sent', $extractor->run( $empty, 'manual' ) );
        $this->assertSame( 'sent', $extractor->run( $title, 'manual' ) );
        $this->assertCount( 2, $calls );

        $this->set( array( 'send_groups' => true ) );
        $this->assertSame( 'empty_body', $extractor->should_process( $empty ) );
        $this->assertSame( 'title_skipped', $extractor->should_process( $title ) );
        $this->assertSame( 'skipped', $extractor->run( $empty, 'manual' ) );
        $this->assertSame( 'skipped: empty_body', get_post_meta( $empty, '_ai4d_extraction_error', true ) );
        $this->assertSame( 'skipped', $extractor->run( $title, 'manual' ) );
        $this->assertSame( 'skipped: title_skipped', get_post_meta( $title, '_ai4d_extraction_error', true ) );
        $this->assertCount( 2, $calls );
    }

    public function test_should_process_can_skip_connection_check() {
        $this->set( array( 'backend_url' => '' ) );
        $id = $this->article();
        $extractor = new AI4D_Topics_Extractor();
        $this->assertSame( 'backend_url_not_configured', $extractor->should_process( $id ) );
        $this->assertNull( $extractor->should_process( $id, false ) );
    }

    // ---- writes on success and failure -----------------------------------------------

    public function test_success_writes_group_and_sent_hash_and_fires_action() {
        $this->set( array( 'send_groups' => true, 'send_titles' => true ) );
        $tag = $this->tag( 'topic-a' );
        $c   = $this->consultation( array( $tag ) );
        $id  = $this->article( array( $tag ), array( 'post_title' => 'Τίτλος' ) );
        $calls = array();
        $this->record( $calls, $this->ok_response() );
        $fired = array();
        add_action( 'ai4d_topics_sent', function ( $post_id ) use ( &$fired ) {
            $fired[] = $post_id;
        } );
        $extractor = new AI4D_Topics_Extractor();

        $this->assertSame( 'sent', $extractor->run( $id, 'manual' ) );

        $sent = json_decode( $calls[0]['body'], true );
        $this->assertSame( (string) $c, $sent['group'] );
        $this->assertSame( 'Τίτλος', $sent['title'] );
        $this->assertSame( (string) $c, get_post_meta( $id, '_ai4d_group', true ) );
        $hash = AI4D_Topics_Extractor::payload_hash( $extractor->payload( get_post( $id ) ) );
        $this->assertSame( $hash, get_post_meta( $id, '_ai4d_sent_hash', true ) );
        $this->assertSame( $hash, AI4D_Topics_Extractor::payload_hash( array_intersect_key( $sent, array_flip( array( 'article', 'title', 'group' ) ) ) ) );
        $this->assertSame( array( $id ), $fired );
        $this->assertFalse( $extractor->is_out_of_date( $id ) );

        // No group any more: the stored group is deleted.
        wp_set_object_terms( $id, array(), 'post_tag' );
        $this->assertSame( 'sent', $extractor->run( $id, 'manual' ) );
        $this->assertSame( '', get_post_meta( $id, '_ai4d_group', true ) );
        $this->assertArrayNotHasKey( 'group', json_decode( $calls[1]['body'], true ) );
    }

    public function test_each_manual_send_recomputes_groups() {
        $this->set( array( 'send_groups' => true ) );
        $tag    = $this->tag( 'topic-a' );
        $c      = $this->consultation( array( $tag ) );
        $first  = $this->article( array( $tag ) );
        $second = $this->article();
        $calls = array();
        $this->record( $calls, $this->ok_response() );
        $extractor = new AI4D_Topics_Extractor();

        $this->assertSame( 'sent', $extractor->run( $first, 'manual' ) );
        $this->assertSame( (string) $c, json_decode( $calls[0]['body'], true )['group'] );

        // Same request: the second article joins the consultation after the first send.
        wp_set_object_terms( $second, array( $tag ), 'post_tag' );
        $this->assertSame( 'sent', $extractor->run( $second, 'manual' ) );
        $this->assertSame( (string) $c, json_decode( $calls[1]['body'], true )['group'] ?? null );
    }

    public function test_refusal_writes_failed_hash() {
        $id = $this->article();
        $calls = array();
        $this->record( $calls, array( 'response' => array( 'code' => 400 ), 'headers' => array(), 'body' => wp_json_encode( array( 'detail' => 'bad' ) ) ) );
        $extractor = new AI4D_Topics_Extractor();

        $this->assertSame( 'failed_refused', $extractor->run( $id, 'manual' ) );

        $this->assertSame( AI4D_Topics_Extractor::payload_hash( $extractor->payload( get_post( $id ) ) ), get_post_meta( $id, '_ai4d_failed_hash', true ) );
        $this->assertSame( 'backend_400', get_post_meta( $id, '_ai4d_extraction_error', true ) );
        $this->assertFalse( $extractor->is_out_of_date( $id ) );
        $this->assertFalse( AI4D_Topics_Extractor::toolkit_down() );
    }

    public function test_is_out_of_date_cases() {
        $this->set( array( 'send_groups' => true ) );
        $tag   = $this->tag( 'topic-a' );
        $other = $this->tag( 'topic-b' );
        $c     = $this->consultation( array( $tag ) );
        $id    = $this->article( array( $tag ) );
        $calls = array();
        $this->record( $calls, $this->ok_response() );
        $extractor = new AI4D_Topics_Extractor();

        $this->assertTrue( $extractor->is_out_of_date( $id ), 'never sent' );

        $extractor->run( $id, 'manual' );
        $this->assertFalse( $extractor->is_out_of_date( $id ), 'just sent' );

        wp_update_post( array( 'ID' => $id, 'post_content' => 'Changed body.' ) );
        $this->assertTrue( $extractor->is_out_of_date( $id ), 'body changed' );

        $extractor->run( $id, 'manual' );
        $this->assertFalse( $extractor->is_out_of_date( $id ) );

        // The consultation's Query Loop now lists another tag: the article has no group.
        global $wpdb;
        $wpdb->update( $wpdb->posts, array( 'post_content' => $this->loop_markup( array( $other ) ) ), array( 'ID' => $c ) );
        clean_post_cache( $c );
        AI4D_Topics_Consultations::reset();
        $this->assertTrue( $extractor->is_out_of_date( $id ), 'group changed' );

        $skipped = $this->article( array(), array() );
        wp_set_object_terms( $skipped, array( 'deliberation' ), 'post_tag' );
        $this->assertFalse( $extractor->is_out_of_date( $skipped ), 'skipped post' );

        $failed = $this->article();
        update_post_meta( $failed, '_ai4d_failed_hash', AI4D_Topics_Extractor::payload_hash( $extractor->payload( get_post( $failed ) ) ) );
        $this->assertFalse( $extractor->is_out_of_date( $failed ), 'failed hash equal' );
    }

    // ---- duplicate skip and the unavailable mark ------------------------------------

    public function test_double_save_sends_once() {
        $id = $this->article();
        $calls = array();
        $this->record( $calls, $this->ok_response() );
        $this->hook();

        wp_update_post( array( 'ID' => $id ) );
        $this->assertCount( 1, $calls );
        AI4D_Topics_Log::clear();
        wp_update_post( array( 'ID' => $id ) );
        $this->assertCount( 1, $calls );
        $this->assertSame( array(), AI4D_Topics_Log::get_all(), 'duplicate logs nothing' );

        $this->assertSame( 'duplicate', ai4d_topics_extractor()->run( $id ) );
        $this->assertCount( 1, $calls );

        // Older than 60 s: sent again.
        update_post_meta( $id, '_ai4d_extracted_at', time() - 61 );
        $this->assertSame( 'sent', ai4d_topics_extractor()->run( $id ) );
        $this->assertCount( 2, $calls );
    }

    public function test_manual_bypasses_duplicate_skip() {
        $id = $this->article();
        $calls = array();
        $this->record( $calls, $this->ok_response() );
        $extractor = new AI4D_Topics_Extractor();

        $this->assertSame( 'sent', $extractor->run( $id ) );
        $this->assertSame( 'sent', $extractor->run( $id, 'manual' ) );
        $this->assertCount( 2, $calls );
    }

    public function test_duplicate_save_while_toolkit_marked_down_is_a_duplicate_not_a_failure() {
        $id    = $this->article();
        $calls = array();
        $this->record( $calls, $this->ok_response() );
        $this->hook();

        wp_update_post( array( 'ID' => $id ) );
        $this->assertCount( 1, $calls );
        $this->assertSame( '', (string) get_post_meta( $id, '_ai4d_extraction_error', true ) );

        // Another post's failure marks the toolkit down.
        AI4D_Topics_Extractor::mark_toolkit_down();
        AI4D_Topics_Log::clear();

        $this->assertSame( 'duplicate', ai4d_topics_extractor()->run( $id ) );
        $this->assertCount( 1, $calls );
        $this->assertSame( '', (string) get_post_meta( $id, '_ai4d_extraction_error', true ), 'a current article gets no error' );
        $this->assertSame( array(), AI4D_Topics_Log::get_all(), 'no failure row' );
    }

    public function test_timeout_marks_unavailable_and_next_saves_skip_without_call() {
        $ids = array();
        for ( $i = 0; $i < 5; $i++ ) {
            $ids[] = $this->article();
        }
        update_post_meta( $ids[1], '_ai4d_topics', $this->existing_topics() );
        $calls = array();
        $this->record( $calls, new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
        $this->hook();

        wp_update_post( array( 'ID' => $ids[0] ) );
        $this->assertCount( 1, $calls );
        $this->assertTrue( AI4D_Topics_Extractor::toolkit_down() );
        $this->assertGreaterThanOrEqual( time() + 299, AI4D_Topics_Extractor::toolkit_down_until() );
        $this->assertSame( 'http_request_failed', get_post_meta( $ids[0], '_ai4d_extraction_error', true ) );

        AI4D_Topics_Log::clear();
        for ( $i = 1; $i < 5; $i++ ) {
            wp_update_post( array( 'ID' => $ids[ $i ] ) );
            $this->assertSame( 'toolkit_unavailable', get_post_meta( $ids[ $i ], '_ai4d_extraction_error', true ) );
        }
        $this->assertCount( 1, $calls );
        $this->assertSame( $this->existing_topics(), get_post_meta( $ids[1], '_ai4d_topics', true ) );
        $this->assertSame( 'failure', AI4D_Topics_Log::get_all()[0]['type'] );
        $this->assertSame( 'toolkit_unavailable', ai4d_topics_extractor()->run( $ids[2] ) );
    }

    public function test_bulk_edit_of_five_against_hanging_toolkit_waits_one_timeout() {
        $ids = array();
        for ( $i = 0; $i < 5; $i++ ) {
            $ids[] = $this->article();
        }
        $count = 0;
        add_filter( 'pre_http_request', function () use ( &$count ) {
            $count++;
            return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 30001 milliseconds' );
        } );
        $this->hook();

        foreach ( $ids as $id ) {
            wp_update_post( array( 'ID' => $id, 'post_content' => 'Edited in bulk.' ) );
        }

        $this->assertSame( 1, $count );
    }

    public function test_manual_tries_while_marked_and_success_clears() {
        $id = $this->article();
        $calls = array();
        $this->record( $calls, $this->ok_response() );
        AI4D_Topics_Extractor::mark_toolkit_down();
        $this->assertTrue( AI4D_Topics_Extractor::toolkit_down() );
        $extractor = new AI4D_Topics_Extractor();

        $this->assertSame( 'toolkit_unavailable', $extractor->run( $id ) );
        $this->assertCount( 0, $calls );

        $this->assertSame( 'sent', $extractor->run( $id, 'manual' ) );
        $this->assertCount( 1, $calls );
        $this->assertFalse( AI4D_Topics_Extractor::toolkit_down() );
        $this->assertSame( 0, AI4D_Topics_Extractor::toolkit_down_until() );
    }

    public function test_config_error_does_not_mark_down() {
        $id = $this->article();
        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->method( 'extract' )->willReturn( array(
            'topics' => array(), 'taxonomy_version' => null, 'error' => 'gateway_not_configured', 'error_class' => 'unavailable',
        ) );

        $this->assertSame( 'failed_unavailable', ( new AI4D_Topics_Extractor( $client ) )->run( $id, 'manual' ) );
        $this->assertFalse( AI4D_Topics_Extractor::toolkit_down() );
    }

    public function test_result_without_error_class_counts_as_unavailable() {
        $id = $this->article();
        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->method( 'extract' )->willReturn( array(
            'topics' => array(), 'taxonomy_version' => null, 'error' => 'backend_500',
        ) );

        $this->assertSame( 'failed_unavailable', ( new AI4D_Topics_Extractor( $client ) )->run( $id, 'manual' ) );
        $this->assertTrue( AI4D_Topics_Extractor::toolkit_down() );
    }

    // ---- other save-path guards -----------------------------------------------------

    public function test_in_flight_marker_set_during_call_and_cleared_after() {
        $id = $this->article();
        $seen  = array();
        $throw = false;
        add_filter( 'pre_http_request', function () use ( $id, &$seen, &$throw ) {
            $seen[] = AI4D_Topics_Extractor::is_in_flight( $id );
            if ( $throw ) {
                throw new RuntimeException( 'mid-call' );
            }
            return $this->ok_response();
        } );
        $extractor = new AI4D_Topics_Extractor();

        $this->assertFalse( AI4D_Topics_Extractor::is_in_flight( $id ) );
        $this->assertSame( 'sent', $extractor->run( $id, 'manual' ) );
        $this->assertSame( array( true ), $seen );
        $this->assertFalse( AI4D_Topics_Extractor::is_in_flight( $id ) );

        $throw = true;
        $this->assertSame( 'plugin_error', $extractor->run( $id, 'manual' ) );
        $this->assertSame( array( true, true ), $seen );
        $this->assertFalse( AI4D_Topics_Extractor::is_in_flight( $id ) );
    }

    public function test_successful_save_makes_no_other_http_call() {
        $id = $this->article();
        $calls = array();
        $this->record( $calls, $this->ok_response() );
        $this->hook();

        wp_update_post( array( 'ID' => $id ) );

        $this->assertSame( array( self::EXTRACT_URL ), array_column( $calls, 'url' ) );
        $this->assertNotEmpty( get_post_meta( $id, '_ai4d_topics', true ) );
    }

    public function test_no_post_writes_during_save() {
        $this->set( array( 'send_groups' => true, 'send_titles' => true ) );
        $tag = $this->tag( 'topic-a' );
        $this->consultation( array( $tag ) );
        $id  = $this->article( array( $tag ) );
        $calls = array();
        $this->record( $calls, $this->ok_response() );
        $fired = 0;
        foreach ( array( 'pre_post_update', 'save_post', 'wp_insert_post', 'set_object_terms' ) as $hook ) {
            add_action( $hook, function () use ( &$fired ) {
                $fired++;
            } );
        }

        $this->assertSame( 'sent', ai4d_topics_extractor()->run( $id, 'manual' ) );

        $this->assertSame( 0, $fired );
    }

    public function test_scheduling_failure_after_success_keeps_success() {
        $id = $this->article();
        $calls = array();
        $this->record( $calls, $this->ok_response() );
        wp_clear_scheduled_hook( 'ai4d_topics_taxonomy_refresh' );
        add_filter( 'pre_schedule_event', function () {
            throw new RuntimeException( 'cron down' );
        } );
        add_action( 'ai4d_topics_sent', function () {
            throw new RuntimeException( 'listener down' );
        } );
        AI4D_Topics_Log::clear();

        $this->assertSame( 'sent', ( new AI4D_Topics_Extractor() )->run( $id, 'manual' ) );

        $this->assertNotEmpty( get_post_meta( $id, '_ai4d_topics', true ) );
        $this->assertSame( '', get_post_meta( $id, '_ai4d_extraction_error', true ) );
        $messages = implode( "\n", array_column( AI4D_Topics_Log::get_all(), 'message' ) );
        $this->assertStringContainsString( 'taxonomy refresh', $messages );
        $this->assertStringContainsString( 'listener down', $messages );
    }

    public function test_bulk_and_reextract_pass_their_source() {
        $id = $this->article();
        $calls = array();
        $this->record( $calls, $this->ok_response() );

        AI4D_Topics_Extractor::mark_toolkit_down();
        $bulk = new AI4D_Topics_Bulk_Reextract();
        $bulk->start( 'all' );
        $bulk->process_step();
        $this->assertCount( 1, $calls );

        AI4D_Topics_Extractor::mark_toolkit_down();
        wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
        $_REQUEST = array( 'post_id' => $id, '_wpnonce' => wp_create_nonce( AI4D_Topics_Admin::NONCE_RE_EXTRACT ) );
        $this->assertTrue( ( new AI4D_Topics_Admin() )->handle_reextract_action() );
        // The extract went out despite the mark, then Re-extract refreshed the suggestions.
        $this->assertCount( 3, $calls );
    }

    public function test_success_and_refusal_delete_retry_meta() {
        $id    = $this->article();
        $retry = array( 'attempts' => 2, 'next_at' => time() + 300 );
        $answer = $this->ok_response();
        add_filter( 'pre_http_request', function () use ( &$answer ) {
            return $answer;
        } );
        $extractor = new AI4D_Topics_Extractor();

        update_post_meta( $id, '_ai4d_retry', $retry );
        $this->assertSame( 'sent', $extractor->run( $id, 'manual' ) );
        $this->assertSame( '', get_post_meta( $id, '_ai4d_retry', true ) );

        update_post_meta( $id, '_ai4d_retry', $retry );
        $answer = array( 'response' => array( 'code' => 422 ), 'headers' => array(), 'body' => '{"detail":"no"}' );
        $this->assertSame( 'failed_refused', $extractor->run( $id, 'manual' ) );
        $this->assertSame( '', get_post_meta( $id, '_ai4d_retry', true ) );

        // An unavailable failure leaves it alone (the runner adds attempts).
        update_post_meta( $id, '_ai4d_retry', $retry );
        $answer = array( 'response' => array( 'code' => 503 ), 'headers' => array(), 'body' => 'down' );
        $this->assertSame( 'failed_unavailable', $extractor->run( $id, 'manual' ) );
        $this->assertSame( $retry, get_post_meta( $id, '_ai4d_retry', true ) );
    }

    public function test_runner_source_logs_only_failures() {
        $id = $this->article();
        $answer = $this->ok_response();
        add_filter( 'pre_http_request', function () use ( &$answer ) {
            return $answer;
        } );
        $extractor = new AI4D_Topics_Extractor();
        AI4D_Topics_Log::clear();

        $this->assertSame( 'sent', $extractor->run( $id, 'runner' ) );
        $skipped = $this->article();
        wp_set_object_terms( $skipped, array( 'deliberation' ), 'post_tag' );
        $this->assertSame( 'skipped', $extractor->run( $skipped, 'runner' ) );
        $this->assertSame( array(), AI4D_Topics_Log::get_all() );

        $answer = array( 'response' => array( 'code' => 503 ), 'headers' => array(), 'body' => 'down' );
        $this->assertSame( 'failed_unavailable', $extractor->run( $id, 'runner' ) );
        $this->assertSame( 'failure', AI4D_Topics_Log::get_all()[0]['type'] );
    }
}
