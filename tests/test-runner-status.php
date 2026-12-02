<?php
class Test_Runner_Status extends AI4D_Topics_Test_Case {

    private $saved_request_time;

    public function setUp(): void {
        parent::setUp();
        $this->saved_request_time      = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
        register_post_type( 'ogd_deliberation', array( 'public' => true, 'hierarchical' => true ) );
        register_post_type( 'ogd_article', array( 'public' => true, 'hierarchical' => true ) );
        $this->settings();
        AI4D_Topics_Log::clear();
        delete_option( AI4D_Topics_Runner::STATE_OPTION );
    }

    public function tearDown(): void {
        if ( $this->saved_request_time === null ) {
            unset( $_SERVER['REQUEST_TIME_FLOAT'] );
        } else {
            $_SERVER['REQUEST_TIME_FLOAT'] = $this->saved_request_time;
        }
        unregister_post_type( 'ogd_article' );
        unregister_post_type( 'ogd_deliberation' );
        unset( $_REQUEST['_wpnonce'] );
        delete_option( 'ai4d_topics_settings' );
        parent::tearDown();
    }

    private function settings( array $extra = array() ): void {
        update_option( 'ai4d_topics_settings', array_merge( array(
            'connection_mode'       => 'direct',
            'backend_url'           => 'https://api.example.com',
            'post_type'             => 'post',
            'consultation_tag'      => 'deliberation',
            'exclude_tags'          => array(),
            'allowed_statuses'      => array( 'publish' ),
            'dry_run'               => false,
            'background_post_types' => array( 'ogd_article' ),
        ), $extra ) );
    }

    private function render(): string {
        ob_start();
        AI4D_Topics_Runner_Status::render_section();
        return (string) ob_get_clean();
    }

    private function loop_markup( int $tag_id ): string {
        return '<!-- wp:query ' . wp_json_encode( array( 'query' => array( 'postType' => 'post', 'perPage' => 10, 'taxQuery' => array( 'post_tag' => array( $tag_id ) ) ) ) ) . ' -->'
            . '<div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div>'
            . '<!-- /wp:query -->';
    }

    private function consultation( string $title, string $content ): int {
        $id = $this->factory->post->create( array( 'post_title' => $title, 'post_status' => 'publish', 'post_content' => $content ) );
        wp_set_object_terms( $id, array( 'deliberation' ), 'post_tag' );
        return $id;
    }

    public function test_status_shows_inactive_reason() {
        $this->settings( array( 'background_post_types' => array() ) );
        $out = $this->render();
        $this->assertStringContainsString( 'Not active', $out );
        $this->assertStringContainsString( 'no switch is on', $out );

        $this->settings( array( 'dry_run' => true ) );
        $out = $this->render();
        $this->assertStringContainsString( 'Not active', $out );
        $this->assertStringContainsString( 'dry-run is on', $out );

        $this->settings( array( 'backend_url' => '' ) );
        $out = $this->render();
        $this->assertStringContainsString( 'Not active', $out );
        $this->assertStringContainsString( 'connection is not configured', $out );

        $this->settings();
        $this->assertStringNotContainsString( 'Not active', $this->render() );
    }

    public function test_status_shows_counts_consultations_and_warnings() {
        // A parent-kind consultation with two articles, one of them sent but missing its similarity row.
        $parent = $this->factory->post->create( array( 'post_type' => 'ogd_deliberation', 'post_title' => 'Parent Consultation Title' ) );
        $c1     = $this->factory->post->create( array( 'post_type' => 'ogd_article', 'post_parent' => $parent, 'post_content' => 'Body' ) );
        $c2     = $this->factory->post->create( array( 'post_type' => 'ogd_article', 'post_parent' => $parent, 'post_content' => 'Body' ) );
        update_post_meta( $c1, '_ai4d_sent_hash', 'h1' );
        update_post_meta( $c1, '_ai4d_resent_404_hash', 'h1' );

        // Two Query Loop consultations over one tag (the article is ambiguous), one with no loop.
        $tag  = (int) $this->factory->tag->create( array( 'name' => 'topic-x' ) );
        $q1   = $this->consultation( 'Loop One', $this->loop_markup( $tag ) );
        $q2   = $this->consultation( 'Loop Two', $this->loop_markup( $tag ) );
        $q3   = $this->consultation( 'Bare Consultation', 'no loop here' );
        $amb  = $this->factory->post->create( array( 'post_content' => 'Body' ) );
        wp_set_object_terms( $amb, array( $tag ), 'post_tag' );

        // A refused article (failed hash of its current payload) and an out-of-date one waiting on retry.
        $refused = $this->factory->post->create( array( 'post_type' => 'ogd_article', 'post_content' => 'Refused body' ) );
        update_post_meta( $refused, '_ai4d_failed_hash', AI4D_Topics_Extractor::payload_hash( ai4d_topics_extractor()->payload( get_post( $refused ) ) ) );
        $waiting = $this->factory->post->create( array( 'post_type' => 'ogd_article', 'post_content' => 'Waiting body' ) );
        update_post_meta( $waiting, '_ai4d_retry', wp_json_encode( array( 'attempts' => 1, 'next_at' => time() + 3600 ) ) );

        $paused = time() + 1800;
        update_option( AI4D_Topics_Runner::STATE_OPTION, array(
            'similar_paused_until' => $paused,
            'systemic_level'       => 1,
            'last_pass'            => array( 'at' => time() - 60, 'status' => 'more', 'sent' => 7, 'failed' => 2, 'skipped' => 1, 'refreshed' => 0 ),
        ) );

        for ( $i = 1; $i <= 6; $i++ ) {
            AI4D_Topics_Log::append( 'failure', 0, 'failrow-' . $i );
        }
        AI4D_Topics_Log::append( 'runner', 0, 'summaryrow' );
        AI4D_Topics_Log::append( 'warning', 0, 'warnrow' );
        AI4D_Topics_Log::append( 'success', 0, 'successrow' );

        $out = $this->render();

        // Consultations table.
        $this->assertStringContainsString( 'Parent Consultation Title', $out );
        $this->assertStringContainsString( '>parent<', $out );
        $this->assertStringContainsString( 'Loop One', $out );
        $this->assertMatchesRegularExpression( '#<td[^>]*>' . $q1 . '</td>\s*<td[^>]*>Loop One</td>\s*<td[^>]*>Query Loop</td>#', $out );
        $this->assertStringContainsString( 'Bare Consultation', $out );
        $this->assertStringContainsString( 'No usable Query Loop', $out );
        $this->assertMatchesRegularExpression( '#<td[^>]*>' . $parent . '</td>\s*<td[^>]*>Parent Consultation Title</td>\s*<td[^>]*>parent</td>\s*<td[^>]*>2</td>#', $out );

        // Ambiguous and missing-after-resend articles.
        $this->assertMatchesRegularExpression( '#ambiguous.*?post=' . $amb . '[^0-9]#is', $out );
        $this->assertMatchesRegularExpression( '#no similarity row.*?post=' . $c1 . '[^0-9]#is', $out );

        // Counts: 1 refused with the systemic note, retry-waiting is part of out of date.
        $this->assertStringContainsString( '1 refused', $out );
        $this->assertStringContainsString( 'possible systemic refusal', $out );
        $this->assertStringContainsString( '1 waiting for a retry', $out );

        // Pauses and the last pass.
        $this->assertStringContainsString( 'Suggestions paused until', $out );
        $this->assertStringContainsString( 'sent 7', $out );

        // Only the last 5 failure rows; no runner summary rows.
        // Failure types only (failure, warning, ...): success rows are not listed.
        $this->assertStringContainsString( 'warnrow', $out );
        $this->assertStringContainsString( 'failrow-6', $out );
        $this->assertStringContainsString( 'failrow-3', $out );
        $this->assertStringNotContainsString( 'failrow-2<', $out );
        $this->assertStringNotContainsString( 'summaryrow', $out );
        $this->assertStringNotContainsString( 'successrow', $out );

        // Controls.
        $this->assertStringContainsString( 'Run now', $out );
        $this->assertStringContainsString( 'ai4d_topics_retry_failed', $out );
    }

    private function status_page( string $status = 'publish' ): int {
        return (int) $this->factory->post->create( array( 'post_type' => 'page', 'post_status' => $status, 'post_title' => 'Status Parent' ) );
    }

    private const MISSING_WORDING    = 'is missing: no consultations come from it; pick another page or None in the settings.';
    private const UNPUBLISHED_WORDING = 'is not published: its child pages are still read; pick another page or None in the settings.';
    private const IGNORED_WORDING    = 'Consultation parent page is ignored: pages are processed as articles.';

    public function test_consultation_kinds() {
        $parent = $this->status_page();
        $this->settings( array( 'consultation_parent_page' => $parent ) );
        $tag  = (int) $this->factory->tag->create( array( 'name' => 'kinds-tag' ) );
        $post = $this->consultation( 'Tagged One', $this->loop_markup( $tag ) );
        $page = (int) $this->factory->post->create( array(
            'post_type' => 'page', 'post_status' => 'publish', 'post_parent' => $parent,
            'post_title' => 'Child Consultation', 'post_content' => $this->loop_markup( $tag ),
        ) );
        AI4D_Topics_Consultations::reset();
        $out = $this->render();
        $this->assertMatchesRegularExpression( '#<td[^>]*>' . $post . '</td>\s*<td[^>]*>Tagged One</td>\s*<td[^>]*>Query Loop</td>#', $out );
        $this->assertMatchesRegularExpression( '#<td[^>]*>' . $page . '</td>\s*<td[^>]*>Child Consultation</td>\s*<td[^>]*>Query Loop \(page\)</td>#', $out );
    }

    public function test_parent_page_warnings() {
        $this->settings( array( 'consultation_parent_page' => 999999 ) );
        AI4D_Topics_Consultations::reset();
        $out = $this->render();
        $this->assertStringContainsString( 'Consultation parent page #999999 ' . self::MISSING_WORDING, $out );
        $this->assertStringNotContainsString( self::UNPUBLISHED_WORDING, $out );

        // A post (not a page): stored directly with update_option, which bypasses sanitize().
        $post = (int) $this->factory->post->create();
        $this->settings( array( 'consultation_parent_page' => $post ) );
        AI4D_Topics_Consultations::reset();
        $out = $this->render();
        $this->assertStringContainsString( 'Consultation parent page #' . $post . ' ' . self::MISSING_WORDING, $out );
        $this->assertStringNotContainsString( self::UNPUBLISHED_WORDING, $out );

        $draft = $this->status_page( 'draft' );
        $this->settings( array( 'consultation_parent_page' => $draft ) );
        AI4D_Topics_Consultations::reset();
        $out = $this->render();
        $this->assertStringContainsString( 'Consultation parent page #' . $draft . ' ' . self::UNPUBLISHED_WORDING, $out );
        $this->assertStringNotContainsString( self::MISSING_WORDING, $out );

        $pub = $this->status_page();
        $this->settings( array( 'consultation_parent_page' => $pub ) );
        AI4D_Topics_Consultations::reset();
        $out = $this->render();
        $this->assertStringNotContainsString( self::MISSING_WORDING, $out );
        $this->assertStringNotContainsString( self::UNPUBLISHED_WORDING, $out );
        $this->assertStringNotContainsString( self::IGNORED_WORDING, $out );
    }

    public function test_parent_page_ignored_notice() {
        $pub = $this->status_page();
        $this->settings( array( 'post_type' => 'page', 'consultation_parent_page' => $pub ) );
        AI4D_Topics_Consultations::reset();
        $out = $this->render();
        $this->assertStringContainsString( self::IGNORED_WORDING, $out );
        $this->assertStringNotContainsString( self::MISSING_WORDING, $out );
        $this->assertStringNotContainsString( self::UNPUBLISHED_WORDING, $out );

        $this->settings( array( 'post_type' => 'page', 'consultation_parent_page' => 999999 ) );
        AI4D_Topics_Consultations::reset();
        $out = $this->render();
        $this->assertStringContainsString( self::IGNORED_WORDING, $out );
        $this->assertStringContainsString( 'Consultation parent page #999999 ' . self::MISSING_WORDING, $out );

        $this->settings( array( 'post_type' => 'page', 'consultation_parent_page' => 0 ) );
        AI4D_Topics_Consultations::reset();
        $out = $this->render();
        $this->assertStringNotContainsString( self::IGNORED_WORDING, $out );
        $this->assertStringNotContainsString( 'Consultation parent page', $out );
    }

    public function test_parent_force_deleted_shows_missing() {
        $parent = $this->status_page();
        $tag    = (int) $this->factory->tag->create( array( 'name' => 'gone-tag' ) );
        $child  = (int) $this->factory->post->create( array(
            'post_type' => 'page', 'post_status' => 'publish', 'post_parent' => $parent,
            'post_title' => 'Orphaned Child', 'post_content' => $this->loop_markup( $tag ),
        ) );
        $this->settings( array( 'consultation_parent_page' => $parent ) );
        AI4D_Topics_Consultations::reset();
        $this->assertStringContainsString( 'Orphaned Child', $this->render() );

        wp_delete_post( $parent, true );
        AI4D_Topics_Consultations::reset();
        $out = $this->render();
        $this->assertStringContainsString( 'Consultation parent page #' . $parent . ' ' . self::MISSING_WORDING, $out );
        $this->assertStringNotContainsString( 'Orphaned Child', $out );
        $this->assertSame( 0, (int) get_post( $child )->post_parent );
    }

    public function test_systemic_note_absent_without_systemic_level() {
        $this->assertStringNotContainsString( 'possible systemic refusal', $this->render() );
        $this->assertStringContainsString( '0 refused', $this->render() );
    }

    public function test_retry_failed_requires_nonce_and_capability() {
        $a = $this->factory->post->create( array( 'post_type' => 'ogd_article', 'post_content' => 'Body' ) );
        update_post_meta( $a, '_ai4d_failed_hash', 'x' );
        update_post_meta( $a, '_ai4d_retry', '{"attempts":1,"next_at":1}' );
        $status = new AI4D_Topics_Runner_Status();

        // No nonce.
        wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
        $this->assertFalse( $status->handle_retry_failed() );
        $this->assertSame( 'x', get_post_meta( $a, '_ai4d_failed_hash', true ) );

        // Bad nonce.
        $_REQUEST['_wpnonce'] = 'nope';
        $this->assertFalse( $status->handle_retry_failed() );
        $this->assertSame( 'x', get_post_meta( $a, '_ai4d_failed_hash', true ) );

        // Valid nonce, but no capability.
        wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );
        $_REQUEST['_wpnonce'] = wp_create_nonce( 'ai4d_topics_retry_failed' );
        $this->assertFalse( $status->handle_retry_failed() );
        $this->assertSame( 'x', get_post_meta( $a, '_ai4d_failed_hash', true ) );

        // Both.
        wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
        $_REQUEST['_wpnonce'] = wp_create_nonce( 'ai4d_topics_retry_failed' );
        $this->assertTrue( $status->handle_retry_failed() );
        $this->assertSame( '', get_post_meta( $a, '_ai4d_failed_hash', true ) );
        $this->assertSame( '', get_post_meta( $a, '_ai4d_retry', true ) );
    }
}

class Test_Runner_Status_Ajax extends WP_Ajax_UnitTestCase {

    private $saved_request_time;
    private $urls = array();

    public function setUp(): void {
        parent::setUp();
        remove_action( 'transition_post_status', array( ai4d_topics_extractor(), 'on_transition_post_status' ), 10 );
        $this->saved_request_time      = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
        // The ajax test case fires admin_init, whose update checks would call wordpress.org.
        remove_all_actions( 'admin_init' );
        register_post_type( 'ogd_article', array( 'public' => true ) );
        update_option( 'ai4d_topics_settings', array(
            'connection_mode'       => 'direct',
            'backend_url'           => 'https://api.example.com',
            'post_type'             => 'post',
            'background_post_types' => array( 'ogd_article' ),
        ) );
        delete_option( AI4D_Topics_Runner::STATE_OPTION );
        add_action( 'wp_ajax_ai4d_topics_runner_now', array( new AI4D_Topics_Runner_Status(), 'ajax_run_now' ) );
        add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
            $this->urls[] = (string) $url;
            if ( strpos( (string) $url, '/extract' ) !== false ) {
                return array(
                    'response' => array( 'code' => 200 ),
                    'headers'  => array(),
                    'body'     => wp_json_encode( array( 'normalized' => array( array( 'topic_id' => 't', 'score' => 3.0, 'parent' => 'p', 'label' => 'L' ) ), 'taxonomy_version' => 'v' ) ),
                );
            }
            return new WP_Error( 'http_request_failed', 'recorded' );
        }, 10, 3 );
        $this->_setRole( 'administrator' );
        $_POST['nonce'] = wp_create_nonce( 'ai4d_topics_runner_now' );
    }

    public function tearDown(): void {
        if ( $this->saved_request_time === null ) {
            unset( $_SERVER['REQUEST_TIME_FLOAT'] );
        } else {
            $_SERVER['REQUEST_TIME_FLOAT'] = $this->saved_request_time;
        }
        unregister_post_type( 'ogd_article' );
        delete_option( 'ai4d_topics_settings' );
        delete_option( AI4D_Topics_Lock::OPTION );
        parent::tearDown();
    }

    private function call(): array {
        try {
            $this->_handleAjax( 'ai4d_topics_runner_now' );
        } catch ( WPAjaxDieContinueException $e ) {
            // expected: wp_send_json_* ends the request
        }
        return json_decode( $this->_last_response, true );
    }

    public function test_run_now_returns_pass_summary_and_respects_lock() {
        $id = $this->factory->post->create( array( 'post_type' => 'ogd_article', 'post_content' => 'Body' ) );

        // Lock held by someone else: busy, nothing sent, no extract call.
        $token = AI4D_Topics_Lock::acquire();
        $res   = $this->call();
        $this->assertTrue( $res['success'] );
        $this->assertSame( 'busy', $res['data']['status'] );
        $this->assertSame( 0, $res['data']['sent'] );
        $this->assertSame( array(), array_values( array_filter( $this->urls, function ( $u ) { return strpos( $u, '/extract' ) !== false; } ) ) );
        $this->assertSame( '', (string) get_post_meta( $id, '_ai4d_topics', true ) );
        AI4D_Topics_Lock::release( $token );

        // Free: one pass, its summary as JSON.
        $this->_last_response = '';
        $res = $this->call();
        $this->assertTrue( $res['success'] );
        $this->assertSame( 1, $res['data']['sent'] );
        $this->assertArrayHasKey( 'status', $res['data'] );
        $this->assertArrayHasKey( 'remaining', $res['data'] );
        $this->assertArrayHasKey( 'next_run', $res['data'] );
        $this->assertNotSame( '', (string) get_post_meta( $id, '_ai4d_topics', true ) );
        $this->assertFalse( AI4D_Topics_Lock::held() );
    }

    public function test_run_now_needs_nonce_and_capability() {
        $_POST['nonce'] = 'bad';
        $res = $this->call();
        $this->assertFalse( $res['success'] );

        $this->_last_response = '';
        $_POST['nonce'] = wp_create_nonce( 'ai4d_topics_runner_now' );
        $this->_setRole( 'editor' );
        $res = $this->call();
        $this->assertFalse( $res['success'] );
    }
}
