<?php
class Test_Admin extends AI4D_Topics_Test_Case {

    public function setUp(): void {
        parent::setUp();
        $admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
        wp_set_current_user( $admin_id );
        update_option( 'ai4d_topics_settings', AI4D_Topics_Settings::get_all() );
    }

    public function tearDown(): void {
        $_REQUEST = array();
        $_REQUEST = array();
        delete_option( 'ai4d_topics_settings' );
        wp_set_current_user( 0 );  // belt-and-braces; tests in this file switch users
        parent::tearDown();
    }

    public function test_settings_page_registered_under_settings_menu() {
        ( new AI4D_Topics_Admin() )->register_settings_page();
        global $submenu;
        $found = false;
        foreach ( $submenu['options-general.php'] ?? array() as $item ) {
            if ( $item[2] === 'ai4d-topics-settings' ) {
                $found = true;
                break;
            }
        }
        $this->assertTrue( $found, 'Settings submenu not registered' );
    }

    public function test_settings_form_field_renders_current_value() {
        update_option( 'ai4d_topics_settings', array_merge(
            AI4D_Topics_Settings::get_all(),
            array( 'backend_url' => 'https://example.com' )
        ) );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_settings_page();
        $output = ob_get_clean();

        $this->assertStringContainsString( 'https://example.com', $output );
    }

    public function test_only_administrators_see_settings_link() {
        $admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
        wp_set_current_user( $admin_id );
        $this->assertTrue( current_user_can( 'manage_options' ) );

        $editor_id = $this->factory->user->create( array( 'role' => 'editor' ) );
        wp_set_current_user( $editor_id );
        $this->assertFalse( current_user_can( 'manage_options' ) );
    }

    public function test_render_settings_page_dies_for_non_admin() {
        $editor = $this->factory->user->create( array( 'role' => 'editor' ) );
        wp_set_current_user( $editor );

        $this->expectException( WPDieException::class );
        ( new AI4D_Topics_Admin() )->render_settings_page();
    }

    public function test_settings_form_renders_all_expected_fields() {
        ob_start();
        ( new AI4D_Topics_Admin() )->render_settings_page();
        $output = ob_get_clean();

        $expected_fields = array(
            'connection_mode',
            'backend_url',
            'toolkit_key',
            'toolkit_key_clear',
            'gateway_url',
            'gateway_key',
            'gateway_key_clear',
            'post_type',
            'include_tag',
            'consultation_parent_page',
            'exclude_tags',
            'dry_run',
            'display_shape',
            'display_top_n',
            'display_show_header',
            'display_header_text',
            'uninstall_behavior',
        );
        foreach ( $expected_fields as $field ) {
            $this->assertStringContainsString(
                "ai4d_topics_settings[{$field}]",
                $output,
                "Form field missing: {$field}"
            );
        }
    }

    private function render_settings_output( array $stored ): string {
        update_option( 'ai4d_topics_settings', array_merge( AI4D_Topics_Settings::get_all(), $stored ) );
        ob_start();
        ( new AI4D_Topics_Admin() )->render_settings_page();
        return ob_get_clean();
    }

    public function test_parent_page_dropdown() {
        $pub   = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Deliberations' ) );
        $draft = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Old' ) );

        $out = $this->render_settings_output( array( 'consultation_parent_page' => $draft ) );
        $this->assertMatchesRegularExpression( '/<option[^>]*value=[\'"]0[\'"][^>]*>\s*— None —/u', $out );
        $this->assertMatchesRegularExpression( '/<option[^>]*value=[\'"]' . $pub . '[\'"][^>]*>\s*Deliberations/', $out );
        $this->assertMatchesRegularExpression( '/<option[^>]*value=[\'"]' . $draft . '[\'"][^>]*selected[^>]*>Old \(not published\)/', $out );

        $out = $this->render_settings_output( array( 'consultation_parent_page' => 999999 ) );
        $this->assertMatchesRegularExpression( '/<option[^>]*selected[^>]*>#999999 \(missing\)/', $out );

        $out = $this->render_settings_output( array( 'consultation_parent_page' => $pub ) );
        $this->assertMatchesRegularExpression( '/<option[^>]*value=[\'"]' . $pub . '[\'"][^>]*selected/', $out );
        $this->assertStringNotContainsString( '(not published)', $out );
    }

    public function test_parent_page_dropdown_unlisted_published_page() {
        $draft = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Hidden top' ) );
        $child = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_parent' => $draft, 'post_title' => 'Under draft' ) );
        $out   = $this->render_settings_output( array( 'consultation_parent_page' => $child ) );
        $this->assertMatchesRegularExpression( '/<option[^>]*value=[\'"]' . $child . '[\'"][^>]*selected[^>]*>Under draft<\/option>/', $out );
        $this->assertSame( 1, preg_match_all( '/value=[\'"]' . $child . '[\'"]/', $out ) );
    }

    public function test_parent_page_dropdown_without_pages() {
        $out = $this->render_settings_output( array( 'consultation_parent_page' => 999999 ) );
        $this->assertStringContainsString( 'ai4d_topics_settings[consultation_parent_page]', $out );
        $this->assertStringContainsString( '— None —', $out );
        $this->assertStringContainsString( '#999999 (missing)', $out );
    }

    public function test_parent_page_row_when_pages_processed() {
        $pub = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Deliberations' ) );
        $out = $this->render_settings_output( array( 'consultation_parent_page' => $pub, 'post_type' => 'page' ) );
        $this->assertStringContainsString( 'Not available while pages are processed as articles.', $out );
        $this->assertMatchesRegularExpression( '/<option[^>]*value=[\'"]' . $pub . '[\'"][^>]*selected/', $out );
    }

    public function test_register_setting_wires_sanitize_callback() {
        ( new AI4D_Topics_Admin() )->register_settings_page();

        global $wp_registered_settings;
        $this->assertArrayHasKey( 'ai4d_topics_settings', $wp_registered_settings );
        $this->assertEquals(
            array( 'AI4D_Topics_Settings', 'sanitize' ),
            $wp_registered_settings['ai4d_topics_settings']['sanitize_callback']
        );
    }

    public function test_metabox_visually_marks_below_threshold_topics() {
        // The metabox shows all topics (admin debugging) but greys out below-threshold
        // ones with a "below threshold" suffix so admins can tune display_min_score.
        update_option( 'ai4d_topics_settings', array_merge(
            AI4D_Topics_Settings::get_all(),
            array( 'display_min_score' => 2.0 )
        ) );
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        update_post_meta( $post_id, '_ai4d_topics', wp_slash( wp_json_encode( array(
            array( 'slug' => 'above', 'score' => 3.0, 'kind' => 'leaf', 'parent' => 'p', 'label' => 'Above-Label' ),
            array( 'slug' => 'below', 'score' => 1.0, 'kind' => 'leaf', 'parent' => 'p', 'label' => 'Below-Label' ),
        ) ) ) );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_metabox( get_post( $post_id ) );
        $output = ob_get_clean();

        $this->assertStringContainsString( 'Above-Label', $output );
        $this->assertStringContainsString( 'Below-Label', $output );
        $this->assertStringContainsString( 'below threshold', $output );
    }

    public function test_metabox_renders_topics_when_meta_present() {
        set_transient( 'ai4d_topics_taxonomy', array(
            'payload' => array( 'topics' => array( array( 'slug' => 'env', 'label' => 'Περιβάλλον' ) ) ),
            'etag'    => 'x',
        ), HOUR_IN_SECONDS );

        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        update_post_meta( $post_id, '_ai4d_topics', wp_json_encode( array(
            array( 'slug' => 'env', 'score' => 0.9, 'kind' => 'parent' ),
        ) ) );
        update_post_meta( $post_id, '_ai4d_extracted_at', time() );
        update_post_meta( $post_id, '_ai4d_taxonomy_version', '2026-05-21-1' );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_metabox( get_post( $post_id ) );
        $output = ob_get_clean();

        $this->assertStringContainsString( 'Περιβάλλον', $output );
        $this->assertStringContainsString( '2026-05-21-1', $output );
        $this->assertStringContainsString( 'Re-extract topics', $output );
    }

    public function test_metabox_shows_no_extraction_yet_message_when_meta_absent() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_metabox( get_post( $post_id ) );
        $output = ob_get_clean();

        $this->assertStringContainsString( 'No extraction yet', $output );
    }

    public function test_metabox_shows_error_when_extraction_failed() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        update_post_meta( $post_id, '_ai4d_extraction_error', 'backend_500' );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_metabox( get_post( $post_id ) );
        $output = ob_get_clean();

        $this->assertStringContainsString( 'backend_500', $output );
    }

    public function test_reextract_handler_rejects_request_without_nonce() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
        wp_set_current_user( $admin_id );

        $_REQUEST = array( 'post_id' => $post_id );
        $admin = new AI4D_Topics_Admin();
        $this->assertFalse( $admin->handle_reextract_action() );
    }

    public function test_reextract_handler_rejects_unauthorized_user() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $subscriber_id = $this->factory->user->create( array( 'role' => 'subscriber' ) );
        wp_set_current_user( $subscriber_id );

        $_REQUEST = array(
            'post_id' => $post_id,
            '_wpnonce' => wp_create_nonce( AI4D_Topics_Admin::NONCE_RE_EXTRACT ),
        );

        $this->assertFalse( ( new AI4D_Topics_Admin() )->handle_reextract_action() );
    }

    public function test_reextract_handler_runs_extractor_for_authorized_request() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
        wp_set_current_user( $admin_id );

        $_REQUEST = array(
            'post_id' => $post_id,
            '_wpnonce' => wp_create_nonce( AI4D_Topics_Admin::NONCE_RE_EXTRACT ),
        );

        $client = $this->createMock( AI4D_Topics_API_Client::class );
        $client->expects( $this->once() )->method( 'extract' )->willReturn( array(
            'topics' => array( array( 'slug' => 'env', 'score' => 0.9, 'kind' => 'parent' ) ),
            'taxonomy_version' => '2026-05-21-1',
            'error' => null,
        ) );

        update_option( 'ai4d_topics_settings', array_merge(
            AI4D_Topics_Settings::get_all(),
            array( 'backend_url' => 'https://api.example.com' )
        ) );

        $admin = new AI4D_Topics_Admin( new AI4D_Topics_Extractor( $client ) );
        $this->assertTrue( $admin->handle_reextract_action() );
        $this->assertNotEmpty( get_post_meta( $post_id, '_ai4d_topics', true ) );
    }

    public function test_clear_handler_rejects_request_without_nonce() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );

        $_REQUEST = array( 'post_id' => $post_id );
        $this->assertFalse( ( new AI4D_Topics_Admin() )->handle_clear_action() );
    }

    public function test_clear_handler_rejects_unauthorized_user() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        $subscriber = $this->factory->user->create( array( 'role' => 'subscriber' ) );
        wp_set_current_user( $subscriber );

        $_REQUEST = array(
            'post_id'  => $post_id,
            '_wpnonce' => wp_create_nonce( AI4D_Topics_Admin::NONCE_CLEAR ),
        );

        $this->assertFalse( ( new AI4D_Topics_Admin() )->handle_clear_action() );
    }

    public function test_clear_handler_deletes_all_topic_meta_for_authorized_request() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        update_post_meta( $post_id, '_ai4d_topics', wp_json_encode( array(
            array( 'slug' => 'env', 'score' => 0.9, 'kind' => 'parent' ),
        ) ) );
        update_post_meta( $post_id, '_ai4d_extracted_at', time() );
        update_post_meta( $post_id, '_ai4d_taxonomy_version', '2026-05-21-1' );
        update_post_meta( $post_id, '_ai4d_extraction_error', 'backend_500' );

        $_REQUEST = array(
            'post_id'  => $post_id,
            '_wpnonce' => wp_create_nonce( AI4D_Topics_Admin::NONCE_CLEAR ),
        );

        $this->assertTrue( ( new AI4D_Topics_Admin() )->handle_clear_action() );

        foreach ( AI4D_Topics_Extractor::TOPIC_META_KEYS as $key ) {
            $this->assertEmpty(
                get_post_meta( $post_id, $key, true ),
                "Expected $key to be cleared"
            );
        }
    }

    public function test_clear_topics_keeps_send_state() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_content' => 'Body.' ) );
        $extractor = new AI4D_Topics_Extractor();
        $hash      = AI4D_Topics_Extractor::payload_hash( $extractor->payload( get_post( $post_id ) ) );
        $similar   = array( 'items' => array( array( 'id' => 7, 'score' => 0.8, 'group' => '3' ) ) );
        update_post_meta( $post_id, '_ai4d_topics', wp_json_encode( array( array( 'slug' => 'env', 'score' => 0.9, 'kind' => 'parent' ) ) ) );
        update_post_meta( $post_id, '_ai4d_extracted_at', time() );
        update_post_meta( $post_id, '_ai4d_sent_hash', $hash );
        update_post_meta( $post_id, '_ai4d_group', '3' );
        update_post_meta( $post_id, '_ai4d_similar', $similar );

        $_REQUEST = array(
            'post_id'  => $post_id,
            '_wpnonce' => wp_create_nonce( AI4D_Topics_Admin::NONCE_CLEAR ),
        );
        $this->assertTrue( ( new AI4D_Topics_Admin() )->handle_clear_action() );

        foreach ( AI4D_Topics_Extractor::TOPIC_META_KEYS as $key ) {
            $this->assertSame( '', get_post_meta( $post_id, $key, true ), "Expected $key to be cleared" );
        }
        $this->assertSame( $hash, get_post_meta( $post_id, '_ai4d_sent_hash', true ) );
        $this->assertSame( '3', get_post_meta( $post_id, '_ai4d_group', true ) );
        $this->assertSame( $similar, get_post_meta( $post_id, '_ai4d_similar', true ) );
        $this->assertFalse( $extractor->is_out_of_date( $post_id ) );
    }

    public function test_clear_handler_appends_cleared_log_event() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );

        $_REQUEST = array(
            'post_id'  => $post_id,
            '_wpnonce' => wp_create_nonce( AI4D_Topics_Admin::NONCE_CLEAR ),
        );

        AI4D_Topics_Log::clear();
        ( new AI4D_Topics_Admin() )->handle_clear_action();

        $events = AI4D_Topics_Log::get_all();
        $this->assertEquals( 'cleared', $events[0]['type'] );
        $this->assertEquals( $post_id, $events[0]['post_id'] );
    }

    public function test_metabox_renders_clear_button_when_topics_present() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        update_post_meta( $post_id, '_ai4d_topics', wp_json_encode( array(
            array( 'slug' => 'env', 'score' => 0.9, 'kind' => 'parent' ),
        ) ) );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_metabox( get_post( $post_id ) );
        $output = ob_get_clean();

        $this->assertStringContainsString( 'Clear topics', $output );
        $this->assertStringContainsString( 'ai4d_topics_clear', $output );
    }

    public function test_metabox_does_not_render_clear_button_when_no_topics() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_metabox( get_post( $post_id ) );
        $output = ob_get_clean();

        $this->assertStringNotContainsString( 'Clear topics', $output );
    }

    public function test_metabox_shows_skipped_label_for_gate_rejection() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        update_post_meta( $post_id, '_ai4d_extraction_error', 'skipped: excluded_tag_matched' );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_metabox( get_post( $post_id ) );
        $output = ob_get_clean();

        $this->assertStringContainsString( 'Last extraction skipped', $output );
        $this->assertStringContainsString( 'excluded_tag_matched', $output );
        // The 'skipped: ' prefix should be stripped from the displayed reason.
        $this->assertStringNotContainsString( 'skipped: excluded_tag_matched', $output );
    }

    public function test_register_metabox_registers_for_configured_post_type() {
        global $wp_meta_boxes;
        $wp_meta_boxes = array();
        set_current_screen( 'post' );

        ( new AI4D_Topics_Admin() )->register_metabox();

        $this->assertArrayHasKey( 'ai4d-topics-metabox', $wp_meta_boxes['post']['side']['default'] ?? array() );
    }

    public function test_column_renders_success_when_topics_meta_present() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        update_post_meta( $post_id, '_ai4d_topics', wp_json_encode( array(
            array( 'slug' => 'a', 'score' => 0.9, 'kind' => 'leaf', 'parent' => 'x' ),
            array( 'slug' => 'b', 'score' => 0.8, 'kind' => 'leaf', 'parent' => 'x' ),
        ) ) );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_column( 'ai4d_topics', $post_id );
        $output = ob_get_clean();

        $this->assertStringContainsString( '#28a745', $output ); // green dot
        $this->assertStringContainsString( '2', $output );
    }

    public function test_column_renders_failure_when_error_meta_present() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        update_post_meta( $post_id, '_ai4d_extraction_error', 'backend_500' );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_column( 'ai4d_topics', $post_id );
        $output = ob_get_clean();

        $this->assertStringContainsString( '#dc3545', $output ); // red dot
    }

    public function test_column_renders_blank_when_no_meta() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_column( 'ai4d_topics', $post_id );
        $output = ob_get_clean();

        $this->assertEquals( '—', trim( $output ) );
    }

    public function test_log_viewer_displays_events() {
        AI4D_Topics_Log::clear();
        AI4D_Topics_Log::append( 'success', 42, 'extracted 3 topics' );

        $admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
        wp_set_current_user( $admin_id );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_log_viewer();
        $output = ob_get_clean();

        $this->assertStringContainsString( 'extracted 3 topics', $output );
        $this->assertStringContainsString( 'success', $output );
    }

    public function test_column_renders_blank_when_topics_array_is_empty() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish' ) );
        update_post_meta( $post_id, '_ai4d_topics', wp_json_encode( array() ) );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_column( 'ai4d_topics', $post_id );
        $output = ob_get_clean();

        $this->assertEquals( '—', trim( $output ) );
    }

    public function test_render_log_viewer_dies_for_non_admin() {
        $editor = $this->factory->user->create( array( 'role' => 'editor' ) );
        wp_set_current_user( $editor );

        $this->expectException( WPDieException::class );
        ( new AI4D_Topics_Admin() )->render_log_viewer();
    }

    public function test_log_viewer_shows_empty_state_when_no_events() {
        AI4D_Topics_Log::clear();

        $admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
        wp_set_current_user( $admin_id );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_log_viewer();
        $output = ob_get_clean();

        $this->assertStringContainsString( 'No events yet', $output );
    }

    public function test_log_viewer_escapes_message_content() {
        AI4D_Topics_Log::clear();
        AI4D_Topics_Log::append( 'failure', 1, '<script>alert(1)</script>' );

        $admin_id = $this->factory->user->create( array( 'role' => 'administrator' ) );
        wp_set_current_user( $admin_id );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_log_viewer();
        $output = ob_get_clean();

        $this->assertStringNotContainsString( '<script>alert(1)</script>', $output );
        $this->assertStringContainsString( '&lt;script&gt;', $output );
    }

    private function render_settings( array $opts ): string {
        update_option( 'ai4d_topics_settings', $opts );
        ob_start();
        ( new AI4D_Topics_Admin() )->render_settings_page();
        return ob_get_clean();
    }

    public function test_mode_switch_marks_the_active_mode() {
        $out = $this->render_settings( array( 'connection_mode' => 'gateway' ) );
        $this->assertMatchesRegularExpression( '/name="ai4d_topics_settings\[connection_mode\]"[^>]*value="gateway"[^>]*checked/', $out );
        $this->assertDoesNotMatchRegularExpression( '/name="ai4d_topics_settings\[connection_mode\]"[^>]*value="direct"[^>]*checked/', $out );
    }

    public function test_settings_page_never_prints_stored_keys() {
        $out = $this->render_settings( array( 'toolkit_key' => 'tk-SECRET-1', 'gateway_key' => 'gk-SECRET-2' ) );
        $this->assertStringNotContainsString( 'tk-SECRET-1', $out );
        $this->assertStringNotContainsString( 'gk-SECRET-2', $out );
        $this->assertSame( 2, substr_count( $out, '<span class="ai4d-key-status">set — leave empty to keep</span>' ) );
    }

    public function test_key_fields_are_empty_password_fields() {
        $out = $this->render_settings( array( 'gateway_key' => 'gk-1' ) );
        foreach ( array( 'toolkit_key', 'gateway_key' ) as $f ) {
            $this->assertMatchesRegularExpression( '/<input[^>]*name="ai4d_topics_settings\[' . $f . '\]"[^>]*>/', $out );
            preg_match( '/<input[^>]*name="ai4d_topics_settings\[' . $f . '\]"[^>]*>/', $out, $m );
            $this->assertStringContainsString( 'type="password"', $m[0] );
            $this->assertStringContainsString( 'value=""', $m[0] );
            $this->assertStringContainsString( 'autocomplete="new-password"', $m[0] );
        }
    }

    public function test_empty_key_shows_not_set() {
        $this->assertSame( 2, substr_count( $this->render_settings( array() ), '<span class="ai4d-key-status">not set</span>' ) );
    }

    public function test_warns_when_gateway_mode_is_incomplete() {
        $out = $this->render_settings( array( 'connection_mode' => 'gateway', 'gateway_url' => 'https://gw.example.com' ) );
        $this->assertStringContainsString( 'gateway_not_configured', $out );
    }

    public function test_no_warning_for_complete_gateway_mode() {
        $out = $this->render_settings( array( 'connection_mode' => 'gateway', 'gateway_url' => 'https://gw.example.com', 'gateway_key' => 'gk-1' ) );
        $this->assertStringNotContainsString( 'gateway_not_configured', $out );
    }

    // ---- v0.2.0: consultations and similar articles ----

    private function stub_http( array &$urls, bool $similar_ok = true ): void {
        add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$urls, $similar_ok ) {
            $urls[] = $url;
            if ( strpos( $url, '/similar' ) !== false ) {
                if ( ! $similar_ok ) {
                    return new WP_Error( 'http_request_failed', 'down' );
                }
                $body = array( 'profile' => 'p1', 'threshold' => 0.8, 'results' => array() );
            } else {
                $body = array( 'normalized' => array(), 'taxonomy_version' => 'v1' );
            }
            return array(
                'headers'  => array(),
                'body'     => wp_json_encode( $body ),
                'response' => array( 'code' => 200, 'message' => 'OK' ),
                'cookies'  => array(),
                'filename' => null,
            );
        }, 10, 3 );
    }

    private function render_page(): string {
        ob_start();
        ( new AI4D_Topics_Admin() )->render_settings_page();
        return ob_get_clean();
    }

    public function test_settings_page_has_consultation_section() {
        register_post_type( 'ogd_article', array( 'public' => true ) );
        $this->factory->post->create( array( 'post_status' => 'publish', 'post_content' => 'Body text' ) );

        $output = $this->render_page();
        unregister_post_type( 'ogd_article' );

        $this->assertStringContainsString( 'Consultations and similar articles', $output );
        foreach ( array( 'send_groups', 'send_titles', 'consultation_tag', 'skip_titles', 'similar_show',
                         'similar_count', 'similar_header_text', 'similar_min_percentile',
                         'similar_same_show', 'similar_same_count', 'similar_same_header_text',
                         'similar_same_min_percentile', 'similar_exclude_prefixes' ) as $field ) {
            $this->assertStringContainsString( "ai4d_topics_settings[{$field}]", $output, $field );
        }
        $this->assertStringContainsString( 'ai4d_topics_settings[background_post_types][]', $output );
        $this->assertStringContainsString( 'value="ogd_article"', $output );
        $this->assertStringContainsString( '<textarea', $output );
        foreach ( AI4D_Topics_Settings::SIMILAR_PERCENTILES as $p ) {
            $this->assertStringContainsString( 'value="' . $p . '"', $output );
        }
        $this->assertMatchesRegularExpression( '/\b1 eligible article/', $output );
        $this->assertStringContainsString( 'rebuilt from title and body', $output );
    }

    public function test_settings_page_does_not_offer_inline_type_as_background_type() {
        $output = $this->render_page();
        $this->assertStringNotContainsString( 'name="ai4d_topics_settings[background_post_types][]" value="post"', $output );
    }

    public function test_settings_saved_notice_shows_out_of_date_count() {
        update_option( 'ai4d_topics_settings', array_merge( AI4D_Topics_Settings::get_all(), array(
            'backend_url' => 'https://api.example.com',
            'send_titles' => true,
        ) ) );
        $this->factory->post->create( array( 'post_status' => 'publish', 'post_content' => 'One' ) );
        $this->factory->post->create( array( 'post_status' => 'publish', 'post_content' => 'Two' ) );

        $_GET['settings-updated'] = 'true';
        $output = $this->render_page();
        unset( $_GET['settings-updated'] );

        $this->assertStringContainsString( '2 articles are out of date and will be re-sent in the background', $output );
    }

    public function test_no_saved_notice_without_settings_updated() {
        update_option( 'ai4d_topics_settings', array_merge( AI4D_Topics_Settings::get_all(), array( 'send_titles' => true ) ) );
        $this->assertStringNotContainsString( 'out of date and will be re-sent', $this->render_page() );
    }

    public function test_metabox_registered_for_background_type() {
        register_post_type( 'ogd_article', array( 'public' => true ) );
        update_option( 'ai4d_topics_settings', array_merge( AI4D_Topics_Settings::get_all(), array( 'background_post_types' => array( 'ogd_article' ) ) ) );
        $admin = new AI4D_Topics_Admin();
        $admin->register_metabox_for_current_screen();

        $this->assertNotFalse( has_action( 'add_meta_boxes_ogd_article', array( $admin, 'register_metabox' ) ) );
        $this->assertNotFalse( has_action( 'add_meta_boxes_post', array( $admin, 'register_metabox' ) ) );

        global $wp_meta_boxes;
        $wp_meta_boxes = array();
        set_current_screen( 'ogd_article' );
        $ogd_id = $this->factory->post->create( array( 'post_type' => 'ogd_article' ) );
        $admin->register_metabox( get_post( $ogd_id ) );
        $this->assertArrayHasKey( 'ai4d-topics-metabox', $wp_meta_boxes['ogd_article']['side']['default'] ?? array() );
        unregister_post_type( 'ogd_article' );
    }

    public function test_column_registered_for_background_type() {
        register_post_type( 'ogd_article', array( 'public' => true ) );
        update_option( 'ai4d_topics_settings', array_merge( AI4D_Topics_Settings::get_all(), array( 'background_post_types' => array( 'ogd_article' ) ) ) );
        $admin = new AI4D_Topics_Admin();
        $admin->register_columns_for_processed_types();

        $this->assertNotFalse( has_filter( 'manage_ogd_article_posts_columns', array( $admin, 'register_column' ) ) );
        $this->assertNotFalse( has_action( 'manage_ogd_article_posts_custom_column', array( $admin, 'render_column' ) ) );
        $this->assertNotFalse( has_filter( 'manage_post_posts_columns', array( $admin, 'register_column' ) ) );
        unregister_post_type( 'ogd_article' );
    }

    public function test_column_hooks_added_on_admin_init() {
        update_option( 'ai4d_topics_settings', array_merge( AI4D_Topics_Settings::get_all(), array( 'background_post_types' => array( 'ogd_article' ) ) ) );
        // Registered on init, after plugins_loaded, the way OpenGov does it.
        register_post_type( 'ogd_article', array( 'public' => true ) );
        $this->assertFalse( has_filter( 'manage_ogd_article_posts_columns' ) );
        remove_all_actions( 'admin_init' ); // core's own callbacks call out to wordpress.org
        ( new AI4D_Topics_Admin() )->register_admin_init_hooks(); // what ai4d_topics_bootstrap() does in the admin

        do_action( 'admin_init' );

        $this->assertNotFalse( has_filter( 'manage_ogd_article_posts_columns' ) );
        unregister_post_type( 'ogd_article' );
    }

    public function test_metabox_shows_group_sent_out_of_date_and_suggestions() {
        register_post_type( 'ogd_article', array( 'public' => true ) );
        update_option( 'ai4d_topics_settings', array_merge( AI4D_Topics_Settings::get_all(), array(
            'background_post_types' => array( 'ogd_article' ),
            'similar_show'          => true,
        ) ) );
        $consultation = $this->factory->post->create( array( 'post_status' => 'publish', 'post_title' => 'Συμβουλευτική Α', 'post_type' => 'post' ) );
        $other_cons   = $this->factory->post->create( array( 'post_status' => 'publish', 'post_title' => 'Διαβούλευση Β', 'post_type' => 'post' ) );
        $post_id = $this->factory->post->create( array( 'post_type' => 'ogd_article', 'post_status' => 'publish', 'post_content' => 'Κείμενο' ) );
        $shown   = $this->factory->post->create( array( 'post_type' => 'ogd_article', 'post_status' => 'publish', 'post_title' => 'Εμφανιζόμενο', 'post_content' => 'Κείμενο 2' ) );
        $hidden  = $this->factory->post->create( array( 'post_type' => 'ogd_article', 'post_status' => 'draft', 'post_title' => 'Κρυμμένο', 'post_content' => 'Κείμενο 3' ) );

        update_post_meta( $post_id, '_ai4d_group', (string) $consultation );
        update_post_meta( $post_id, '_ai4d_extracted_at', 1700000000 );
        update_post_meta( $post_id, '_ai4d_sent_hash', 'stale' );
        update_post_meta( $post_id, '_ai4d_similar', wp_slash( wp_json_encode( array(
            'fetched_at' => 1700000100,
            'profile'    => 'el-mpnet-body',
            'threshold'  => 0.8123,
            'items'      => array(
                array( 'id' => $shown, 'score' => 0.91, 'group' => (string) $other_cons ),
                array( 'id' => $hidden, 'score' => 0.85, 'group' => (string) $other_cons ),
            ),
        ) ) ) );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_metabox( get_post( $post_id ) );
        $output = ob_get_clean();
        unregister_post_type( 'ogd_article' );

        $this->assertStringContainsString( 'Συμβουλευτική Α', $output );
        $this->assertStringContainsString( 'Out of date', $output );
        $this->assertStringContainsString( 'Last sent', $output );
        $this->assertStringContainsString( 'Εμφανιζόμενο', $output );
        $this->assertStringContainsString( '0.91', $output );
        $this->assertStringContainsString( 'Διαβούλευση Β', $output );
        $this->assertStringContainsString( 'el-mpnet-body', $output );
        $this->assertStringContainsString( '0.8123', $output );
        $this->assertStringContainsString( '2023-11-14', $output ); // fetched_at
        $this->assertSame( 1, substr_count( $output, '(hidden on the page)' ) );
        $this->assertMatchesRegularExpression( '/Κρυμμένο.*\(hidden on the page\)/su', $output );
    }

    private function metabox_fixture( array $settings, array $same_override = array(), $threshold = 0.5 ): array {
        update_option( 'ai4d_topics_settings', array_merge( AI4D_Topics_Settings::get_all(), array(
            'similar_show'             => false,
            'send_groups'              => true,
            'similar_same_show'        => true,
            'similar_same_count'       => 1,
            'similar_count'            => 1,
            'similar_exclude_prefixes' => array( 'ΜΕΡΟΣ' ),
        ), $settings ) );
        $mk   = function ( $title, $type = 'post', $status = 'publish' ) {
            return $this->factory->post->create( array( 'post_type' => $type, 'post_status' => $status, 'post_title' => $title, 'post_content' => 'Body text' ) );
        };
        $c1   = $mk( 'Cons One' );
        $c3   = $mk( 'Cons Three' );
        $grp  = function ( $id, $g ) { update_post_meta( $id, '_ai4d_group', (string) $g ); return $id; };
        $main = $grp( $mk( 'MAIN' ), $c3 );
        $nb   = $grp( $mk( 'NEIGHBOUR' ), $c3 );
        $sib  = $grp( $mk( 'SIB ONE' ), $c3 );
        $sib2 = $grp( $mk( 'SIB TWO' ), $c3 );
        $part = $grp( $mk( 'ΜΕΡΟΣ Β' ), $c1 );
        $a    = $grp( $mk( 'ARTICLE A' ), $c1 );
        $a2   = $grp( $mk( 'ARTICLE A2' ), $c1 );
        $drf  = $mk( 'DRAFT ONE', 'post', 'draft' );
        $u1   = $mk( 'U ONE' );
        $u2   = $mk( 'U TWO' );
        $item = function ( $id, $g = null ) { return array( 'id' => $id, 'score' => 0.9, 'group' => $g === null ? null : (string) $g ); };
        $same = array_merge( array(
            'fetched_at' => 1700000100,
            'group'      => (string) $c3,
            'threshold'  => 0.6,
            'items'      => array( $item( $nb, $c3 ), $item( $sib, $c3 ), $item( $sib2, $c3 ) ),
            'neighbours' => array( $nb ),
        ), $same_override );
        update_post_meta( $main, '_ai4d_similar', wp_json_encode( array(
            'fetched_at' => 1700000100,
            'profile'    => 'p1',
            'threshold'  => $threshold,
            'items'      => array( $item( $part, $c1 ), $item( $a, $c1 ), $item( $drf ), $item( $sib, $c1 ), $item( $a2, $c1 ), $item( $u1 ), $item( $u2 ) ),
            'same'       => $same,
        ) ) );
        return array( $main, $c3 );
    }

    private function metabox_html( int $post_id ): string {
        ob_start();
        ( new AI4D_Topics_Admin() )->render_metabox( get_post( $post_id ) );
        return ob_get_clean();
    }

    public function test_metabox_two_lists_with_reasons() {
        list( $main ) = $this->metabox_fixture( array( 'similar_same_show' => true ), array( 'fetched_at' => 1700200000 ) );
        $out = $this->metabox_html( $main );
        $this->assertStringContainsString( 'Other consultations', $out );
        $this->assertStringContainsString( 'Same consultation', $out );
        $this->assertStringContainsString( 'Same consultation</strong> <small>(fetched ' . date_i18n( 'Y-m-d H:i', 1700200000 ) . ', threshold 0.6)', $out );
        foreach ( array( '(hidden on the page)', '(next to this article)', '(title prefix excluded)', '(shown under same consultation)', '(another item from this consultation is shown)', '(beyond the item count)' ) as $text ) {
            $this->assertStringContainsString( $text, $out, $text );
        }
        $this->assertStringContainsString( 'Cons One', $out );
    }

    public function test_metabox_lists_with_show_switch_off() {
        list( $main ) = $this->metabox_fixture( array( 'similar_show' => false ) );
        $out = $this->metabox_html( $main );
        $this->assertStringContainsString( 'Other consultations', $out );
        $this->assertStringContainsString( 'Same consultation', $out );
        $this->assertStringContainsString( 'ARTICLE A', $out );
        $this->assertStringContainsString( 'SIB ONE', $out );
    }

    public function test_metabox_same_switch_off_note() {
        list( $main ) = $this->metabox_fixture( array( 'similar_same_show' => false ) );
        $out = $this->metabox_html( $main );
        $this->assertStringContainsString( 'Not shown: same-consultation switch is off', $out );
        $this->assertStringContainsString( 'SIB ONE', $out );
        // The same-list row: no reason (passed its filters) but greyed, since the section is not shown.
        $this->assertStringContainsString( '<li style="color:#888">SIB ONE <small>(0.90)</small></li>', $out );
    }

    public function test_metabox_no_threshold_note() {
        list( $main ) = $this->metabox_fixture( array(), array(), null );
        $this->assertStringContainsString( 'Not shown: no threshold (Toolkit default has none on the active profile)', $this->metabox_html( $main ) );
    }

    public function test_metabox_standard_clause_note() {
        list( $main ) = $this->metabox_fixture( array() );
        $stored = AI4D_Topics_Suggestions::get( $main );
        $stored['source_standard_clause'] = true;
        update_post_meta( $main, '_ai4d_similar', wp_json_encode( $stored ) );
        $this->assertStringContainsString( 'Not shown: the toolkit treats this article as a standard clause', $this->metabox_html( $main ) );
    }

    public function test_metabox_group_changed_note() {
        list( $main ) = $this->metabox_fixture( array() );
        update_post_meta( $main, '_ai4d_group', 'elsewhere' );
        $this->assertStringContainsString( esc_html( "Not shown: the article's consultation has changed since the fetch" ), $this->metabox_html( $main ) );
    }

    public function test_reextract_click_one_similar_request() {
        register_post_type( 'ogd_deliberation', array( 'public' => true, 'hierarchical' => true ) );
        register_post_type( 'ogd_article', array( 'public' => true, 'hierarchical' => true ) );
        update_option( 'ai4d_topics_settings', array_merge( AI4D_Topics_Settings::get_all(), array(
            'backend_url'           => 'https://api.example.com',
            'send_groups'           => true,
            'similar_same_show'     => true,
            'background_post_types' => array( 'ogd_article' ),
        ) ) );
        AI4D_Topics_Consultations::reset();
        wp_clear_scheduled_hook( 'ai4d_topics_runner' );
        $parent  = $this->factory->post->create( array( 'post_type' => 'ogd_deliberation', 'post_status' => 'publish' ) );
        $post_id = $this->factory->post->create( array( 'post_type' => 'ogd_article', 'post_status' => 'publish', 'post_parent' => $parent, 'post_content' => 'Body' ) );
        $same    = array( 'fetched_at' => 1700000000, 'group' => (string) $parent, 'threshold' => 0.7, 'items' => array( array( 'id' => 12345, 'score' => 0.8, 'group' => (string) $parent ) ), 'neighbours' => array() );
        update_post_meta( $post_id, '_ai4d_similar', wp_json_encode( array( 'fetched_at' => 1, 'items' => array(), 'same' => $same ) ) );
        $_REQUEST = array( 'post_id' => $post_id, '_wpnonce' => wp_create_nonce( AI4D_Topics_Admin::NONCE_RE_EXTRACT ) );
        $urls = array();
        $this->stub_http( $urls );

        $this->assertTrue( ( new AI4D_Topics_Admin() )->handle_reextract_action() );
        $similar = array_values( array_filter( $urls, function ( $u ) { return strpos( $u, '/similar' ) !== false; } ) );
        unregister_post_type( 'ogd_article' );
        unregister_post_type( 'ogd_deliberation' );

        $this->assertCount( 1, $similar );
        $this->assertSame( (string) $parent, (string) get_post_meta( $post_id, '_ai4d_group', true ) );
        $stored = AI4D_Topics_Suggestions::get( $post_id );
        $this->assertSame( $same, $stored['same'] );
    }

    public function test_reextract_refreshes_suggestions_with_all_switches_off() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_content' => 'Body' ) );
        update_option( 'ai4d_topics_settings', array_merge( AI4D_Topics_Settings::get_all(), array( 'backend_url' => 'https://api.example.com' ) ) );
        wp_clear_scheduled_hook( 'ai4d_topics_runner' );
        $_REQUEST = array( 'post_id' => $post_id, '_wpnonce' => wp_create_nonce( AI4D_Topics_Admin::NONCE_RE_EXTRACT ) );
        $urls = array();
        $this->stub_http( $urls );

        $this->assertTrue( ( new AI4D_Topics_Admin() )->handle_reextract_action() );

        $this->assertCount( 2, $urls );
        $this->assertStringContainsString( 'extract', $urls[0] );
        $this->assertStringContainsString( '/similar', $urls[1] );
        $this->assertNotEmpty( get_post_meta( $post_id, '_ai4d_similar', true ) );
        $this->assertFalse( wp_next_scheduled( 'ai4d_topics_runner' ) );
    }

    public function test_reextract_catches_exceptions() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_content' => 'Body' ) );
        update_option( 'ai4d_topics_settings', array_merge( AI4D_Topics_Settings::get_all(), array( 'backend_url' => 'https://api.example.com' ) ) );
        $_REQUEST = array( 'post_id' => $post_id, '_wpnonce' => wp_create_nonce( AI4D_Topics_Admin::NONCE_RE_EXTRACT ) );
        $urls = array();
        $this->stub_http( $urls );

        $suggestions = $this->createMock( AI4D_Topics_Suggestions::class );
        $suggestions->method( 'refresh' )->willThrowException( new RuntimeException( 'boom' ) );

        $admin = new AI4D_Topics_Admin( null, $suggestions );
        $this->assertFalse( $admin->handle_reextract_action() );

        $found = false;
        foreach ( AI4D_Topics_Log::get_all() as $e ) {
            if ( strpos( $e['message'], 'boom' ) !== false ) {
                $found = true;
            }
        }
        $this->assertTrue( $found, 'no log row for the exception' );
    }

    public function test_reextract_does_not_refresh_suggestions_when_extract_failed() {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_content' => 'Body' ) );
        update_option( 'ai4d_topics_settings', array_merge( AI4D_Topics_Settings::get_all(), array( 'backend_url' => 'https://api.example.com' ) ) );
        $_REQUEST = array( 'post_id' => $post_id, '_wpnonce' => wp_create_nonce( AI4D_Topics_Admin::NONCE_RE_EXTRACT ) );
        $urls = array();
        add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$urls ) {
            $urls[] = $url;
            return new WP_Error( 'http_request_failed', 'down' );
        }, 10, 3 );

        $this->assertTrue( ( new AI4D_Topics_Admin() )->handle_reextract_action() );
        $this->assertCount( 1, $urls );
    }

    private function reextract_with_similar_answer( array $answer ): int {
        $post_id = $this->factory->post->create( array( 'post_status' => 'publish', 'post_content' => 'Body' ) );
        update_option( 'ai4d_topics_settings', array_merge( AI4D_Topics_Settings::get_all(), array( 'backend_url' => 'https://api.example.com' ) ) );
        $_REQUEST = array( 'post_id' => $post_id, '_wpnonce' => wp_create_nonce( AI4D_Topics_Admin::NONCE_RE_EXTRACT ) );
        $urls = array();
        $this->stub_http( $urls );
        $client = new class( $answer ) extends AI4D_Topics_API_Client {
            private $answer;
            public function __construct( $answer ) { $this->answer = $answer; }
            public function get_similar( int $post_id, array $params = array() ): array { return $this->answer; }
        };
        AI4D_Topics_Log::clear();
        $admin = new AI4D_Topics_Admin( null, new AI4D_Topics_Suggestions( $client ) );
        $this->assertTrue( $admin->handle_reextract_action() );
        return $post_id;
    }

    /** @dataProvider similar_failure_codes */
    public function test_reextract_logs_failed_suggestions_fetch_and_metabox_shows_it( $code ) {
        $post_id = $this->reextract_with_similar_answer(
            array( 'data' => null, 'error' => $code, 'error_class' => 'unavailable', 'not_found' => false )
        );

        $rows = array_filter( AI4D_Topics_Log::get_all(), function ( $e ) use ( $code ) {
            return strpos( $e['message'], $code ) !== false;
        } );
        $this->assertCount( 1, $rows );
        $this->assertSame( $post_id, (int) reset( $rows )['post_id'] );

        ob_start();
        ( new AI4D_Topics_Admin() )->render_metabox( get_post( $post_id ) );
        $output = ob_get_clean();
        $this->assertStringContainsString( 'Suggestions: last fetch failed (' . $code . ')', $output );
    }

    public function similar_failure_codes(): array {
        return array( array( 'gateway_UNAUTHORIZED' ), array( 'gateway_TOOL_ERROR_502' ) );
    }

    public function test_reextract_logs_missing_similarity_row() {
        $post_id = $this->reextract_with_similar_answer(
            array( 'data' => null, 'error' => 'backend_404', 'error_class' => 'refused', 'not_found' => true )
        );
        $messages = implode( "\n", array_column( AI4D_Topics_Log::get_all(), 'message' ) );
        $this->assertStringContainsString( 'no similarity row', $messages );
    }

    public function test_send_titles_row_carries_eligible_note_and_skip_titles_does_not() {
        $this->factory->post->create( array( 'post_status' => 'publish', 'post_content' => 'Body text' ) );
        $output = $this->render_page();
        $row = function ( string $field ) use ( $output ) {
            $start = strpos( $output, 'name="ai4d_topics_settings[' . $field . ']' );
            $end   = strpos( $output, '</tr>', $start );
            return substr( $output, $start, $end - $start );
        };
        $this->assertStringContainsString( 'eligible article', $row( 'send_titles' ) );
        $this->assertStringNotContainsString( 'eligible article', $row( 'skip_titles' ) );
    }

    public function test_settings_page_shows_stored_unregistered_background_type_ticked() {
        update_option( 'ai4d_topics_settings', array_merge( AI4D_Topics_Settings::get_all(), array( 'background_post_types' => array( 'ogd_gone' ) ) ) );
        $output = $this->render_page();
        $this->assertMatchesRegularExpression( '/background_post_types\]\[\]"\s+value="ogd_gone"\s+checked=\'checked\'/', $output );
        $this->assertStringContainsString( '(not registered right now; kept)', $output );
    }
}
