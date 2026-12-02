<?php
class Test_Settings extends WP_UnitTestCase {

    const STORED = array( 'toolkit_key' => 'tk-1', 'gateway_key' => 'gk-1' );

    public function tearDown(): void {
        delete_option( 'ai4d_topics_settings' );
        unregister_post_type( 'ogd_article' );
        $GLOBALS['wp_settings_errors'] = array();
        parent::tearDown();
    }

    public function test_defaults_when_no_option_saved() {
        $settings = AI4D_Topics_Settings::get_all();
        $this->assertEquals( '', $settings['backend_url'] );
        $this->assertEquals( 'post', $settings['post_type'] );
        $this->assertEquals( '', $settings['include_tag'] );
        $this->assertEquals( array( 'deliberation' ), $settings['exclude_tags'] );
        $this->assertEquals( array( 'publish' ), $settings['allowed_statuses'] );
        $this->assertEquals( array(), $settings['allowed_authors'] );
        $this->assertFalse( $settings['dry_run'] );
        $this->assertEquals( 'compact', $settings['display_shape'] );
        $this->assertEquals( 5, $settings['display_top_n'] );
        $this->assertEquals( 2.0, $settings['display_min_score'] );
        $this->assertArrayNotHasKey( 'display_position', $settings );
        $this->assertTrue( $settings['display_show_header'] );
        $this->assertEquals( 'Θεματικές ενότητες', $settings['display_header_text'] );
        $this->assertEquals( 'AI-generated', $settings['display_ai_disclosure_text'] );
        $this->assertEquals( 'keep_meta', $settings['uninstall_behavior'] );
    }

    public function test_get_single_returns_default_when_unset() {
        $this->assertEquals( 'post', AI4D_Topics_Settings::get( 'post_type' ) );
    }

    public function test_saved_values_override_defaults() {
        update_option( 'ai4d_topics_settings', array( 'post_type' => 'article' ) );
        $this->assertEquals( 'article', AI4D_Topics_Settings::get( 'post_type' ) );
        $this->assertEquals( 'post', (new AI4D_Topics_Settings())->defaults()['post_type'] );
    }

    public function test_sanitize_trims_and_lowercases_include_tag() {
        $sanitized = AI4D_Topics_Settings::sanitize( array( 'include_tag' => '  Article  ' ) );
        $this->assertEquals( 'article', $sanitized['include_tag'] );
    }

    public function test_sanitize_normalizes_exclude_tags_string_to_array() {
        $sanitized = AI4D_Topics_Settings::sanitize( array( 'exclude_tags' => 'deliberation, DRAFT , deliberation' ) );
        $this->assertEquals( array( 'deliberation', 'draft' ), $sanitized['exclude_tags'] );
    }

    public function test_sanitize_rejects_invalid_backend_url() {
        $sanitized = AI4D_Topics_Settings::sanitize( array( 'backend_url' => 'ftp://example.com' ) );
        $this->assertEquals( '', $sanitized['backend_url'] );
    }

    public function test_sanitize_accepts_http_and_https_backend_url() {
        $http = AI4D_Topics_Settings::sanitize( array( 'backend_url' => 'http://localhost:8000' ) );
        $this->assertEquals( 'http://localhost:8000', $http['backend_url'] );
        $https = AI4D_Topics_Settings::sanitize( array( 'backend_url' => 'https://api.example.com' ) );
        $this->assertEquals( 'https://api.example.com', $https['backend_url'] );
    }

    public function test_sanitize_strips_trailing_slash_from_backend_url() {
        $sanitized = AI4D_Topics_Settings::sanitize( array( 'backend_url' => 'https://api.example.com/' ) );
        $this->assertEquals( 'https://api.example.com', $sanitized['backend_url'] );
    }

    public function test_sanitize_clamps_display_top_n() {
        $low  = AI4D_Topics_Settings::sanitize( array( 'display_top_n' => 0 ) );
        $high = AI4D_Topics_Settings::sanitize( array( 'display_top_n' => 999 ) );
        $this->assertEquals( 1, $low['display_top_n'] );
        $this->assertEquals( 20, $high['display_top_n'] );
    }

    public function test_sanitize_clamps_display_min_score() {
        $negative = AI4D_Topics_Settings::sanitize( array( 'display_min_score' => -1.5 ) );
        $huge     = AI4D_Topics_Settings::sanitize( array( 'display_min_score' => 999 ) );
        $float    = AI4D_Topics_Settings::sanitize( array( 'display_min_score' => '2.5' ) );
        $this->assertEquals( 0.0, $negative['display_min_score'] );
        $this->assertEquals( 10.0, $huge['display_min_score'] );
        $this->assertEquals( 2.5, $float['display_min_score'] );
    }

    public function test_sanitize_rejects_unknown_display_shape() {
        $sanitized = AI4D_Topics_Settings::sanitize( array( 'display_shape' => 'pie-chart' ) );
        $this->assertEquals( 'compact', $sanitized['display_shape'] );
    }

    public function test_sanitize_drops_legacy_display_position_key() {
        // display_position was removed in 0.1.10 (topics always render before
        // the article body). The sanitize whitelist must drop it.
        $sanitized = AI4D_Topics_Settings::sanitize( array( 'display_position' => 'before' ) );
        $this->assertArrayNotHasKey( 'display_position', $sanitized );
    }

    public function test_defaults_include_connection_settings() {
        $s = AI4D_Topics_Settings::get_all();
        $this->assertSame( 'direct', $s['connection_mode'] );
        $this->assertSame( '', $s['toolkit_key'] );
        $this->assertSame( '', $s['gateway_url'] );
        $this->assertSame( '', $s['gateway_key'] );
    }

    public function test_sanitize_rejects_unknown_connection_mode() {
        $this->assertSame( 'direct', AI4D_Topics_Settings::sanitize( array( 'connection_mode' => 'proxy' ) )['connection_mode'] );
        $this->assertSame( 'gateway', AI4D_Topics_Settings::sanitize( array( 'connection_mode' => 'gateway' ) )['connection_mode'] );
    }

    public function test_sanitize_normalizes_gateway_url() {
        $this->assertSame( 'https://gw.example.com', AI4D_Topics_Settings::sanitize( array( 'gateway_url' => ' https://gw.example.com/ ' ) )['gateway_url'] );
        $this->assertSame( '', AI4D_Topics_Settings::sanitize( array( 'gateway_url' => 'ftp://gw.example.com' ) )['gateway_url'] );
    }

    public function test_sanitize_keeps_stored_keys_when_posted_empty() {
        update_option( 'ai4d_topics_settings', self::STORED );
        $out = AI4D_Topics_Settings::sanitize( array( 'toolkit_key' => '', 'gateway_key' => '' ) );
        $this->assertSame( 'tk-1', $out['toolkit_key'] );
        $this->assertSame( 'gk-1', $out['gateway_key'] );
    }

    public function test_sanitize_keeps_stored_keys_on_unrelated_save() {
        update_option( 'ai4d_topics_settings', self::STORED );
        $out = AI4D_Topics_Settings::sanitize( array( 'display_top_n' => 7 ) );
        $this->assertSame( 7, $out['display_top_n'] );
        $this->assertSame( 'tk-1', $out['toolkit_key'] );
        $this->assertSame( 'gk-1', $out['gateway_key'] );
    }

    public function test_sanitize_trims_pasted_key() {
        $this->assertSame( 'gk-2', AI4D_Topics_Settings::sanitize( array( 'gateway_key' => "  gk-2\n" ) )['gateway_key'] );
    }

    public function test_sanitize_rejects_key_with_line_break_and_keeps_stored() {
        update_option( 'ai4d_topics_settings', self::STORED );
        $out = AI4D_Topics_Settings::sanitize( array( 'gateway_key' => "gk-evil\r\nX-Injected: 1" ) );
        $this->assertSame( 'gk-1', $out['gateway_key'] );
        $this->assertNotEmpty( get_settings_errors( 'ai4d_topics_settings' ) );
        // An invalid typed key ignores the clear box too (decision 5).
        $out = AI4D_Topics_Settings::sanitize( array( 'gateway_key' => "gk evil", 'gateway_key_clear' => '1' ) );
        $this->assertSame( 'gk-1', $out['gateway_key'] );
    }

    public function test_sanitize_clear_box_removes_only_that_key() {
        update_option( 'ai4d_topics_settings', self::STORED );
        $out = AI4D_Topics_Settings::sanitize( array( 'gateway_key' => '', 'gateway_key_clear' => '1' ) );
        $this->assertSame( '', $out['gateway_key'] );
        $this->assertSame( 'tk-1', $out['toolkit_key'] );
        $this->assertArrayNotHasKey( 'gateway_key_clear', $out );
    }

    public function test_sanitize_typed_key_wins_over_clear_box() {
        update_option( 'ai4d_topics_settings', self::STORED );
        $out = AI4D_Topics_Settings::sanitize( array( 'gateway_key' => 'gk-3', 'gateway_key_clear' => '1' ) );
        $this->assertSame( 'gk-3', $out['gateway_key'] );
    }

    public function test_sanitize_is_idempotent_on_first_save() {
        // WP sanitizes twice when the option doesn't exist yet (update_option → add_option).
        $once = AI4D_Topics_Settings::sanitize( array( 'connection_mode' => 'gateway', 'gateway_url' => 'https://gw.example.com', 'gateway_key' => 'gk-1', 'toolkit_key_clear' => '1' ) );
        $this->assertSame( $once, AI4D_Topics_Settings::sanitize( $once ) );
    }

    public function test_save_through_wordpress_keeps_keys_on_later_save() {
        register_setting( 'ai4d_topics_settings_group', 'ai4d_topics_settings', array( 'sanitize_callback' => array( 'AI4D_Topics_Settings', 'sanitize' ) ) );
        update_option( 'ai4d_topics_settings', array( 'connection_mode' => 'gateway', 'gateway_url' => 'https://gw.example.com', 'gateway_key' => 'gk-1' ) );
        update_option( 'ai4d_topics_settings', array( 'connection_mode' => 'gateway', 'gateway_url' => 'https://gw.example.com', 'gateway_key' => '', 'display_top_n' => 9 ) );
        $this->assertSame( 'gk-1', get_option( 'ai4d_topics_settings' )['gateway_key'] );
        $this->assertSame( 9, get_option( 'ai4d_topics_settings' )['display_top_n'] );
    }

    public function test_connection_direct() {
        update_option( 'ai4d_topics_settings', array( 'backend_url' => 'https://tk.example.com', 'toolkit_key' => 'tk-1', 'gateway_url' => 'https://gw.example.com', 'gateway_key' => 'gk-1' ) );
        $this->assertSame( array( 'mode' => 'direct', 'base_url' => 'https://tk.example.com', 'key' => 'tk-1', 'error' => null ), AI4D_Topics_Settings::connection() );
    }

    public function test_connection_direct_without_url() {
        $this->assertSame( 'backend_url_not_configured', AI4D_Topics_Settings::connection()['error'] );
    }

    public function test_connection_gateway() {
        update_option( 'ai4d_topics_settings', array( 'connection_mode' => 'gateway', 'gateway_url' => 'https://gw.example.com', 'gateway_key' => 'gk-1' ) );
        $this->assertSame( array( 'mode' => 'gateway', 'base_url' => 'https://gw.example.com', 'key' => 'gk-1', 'error' => null ), AI4D_Topics_Settings::connection() );
    }

    public function test_connection_gateway_needs_url_and_key_and_never_falls_back() {
        update_option( 'ai4d_topics_settings', array( 'connection_mode' => 'gateway', 'backend_url' => 'https://tk.example.com', 'gateway_url' => 'https://gw.example.com' ) );
        $c = AI4D_Topics_Settings::connection();
        $this->assertSame( 'gateway_not_configured', $c['error'] );
        $this->assertSame( 'https://gw.example.com', $c['base_url'] );
        update_option( 'ai4d_topics_settings', array( 'connection_mode' => 'gateway', 'backend_url' => 'https://tk.example.com', 'gateway_key' => 'gk-1' ) );
        $this->assertSame( 'gateway_not_configured', AI4D_Topics_Settings::connection()['error'] );
    }

    public function test_connection_treats_unknown_stored_mode_as_direct() {
        update_option( 'ai4d_topics_settings', array( 'connection_mode' => 'bogus', 'backend_url' => 'https://tk.example.com' ) );
        $this->assertSame( 'direct', AI4D_Topics_Settings::connection()['mode'] );
    }

    public function test_new_defaults() {
        $d = ( new AI4D_Topics_Settings() )->defaults();
        $this->assertSame( false, $d['send_groups'] );
        $this->assertSame( false, $d['send_titles'] );
        $this->assertSame( array(), $d['background_post_types'] );
        $this->assertSame( 'deliberation', $d['consultation_tag'] );
        $this->assertSame( array(), $d['skip_titles'] );
        $this->assertSame( false, $d['similar_show'] );
        $this->assertSame( '', $d['similar_count'] );
        $this->assertSame( 'Σχετικά άρθρα από άλλες διαβουλεύσεις', $d['similar_header_text'] );
        $this->assertSame( '', $d['similar_min_percentile'] );
        $this->assertSame( false, $d['similar_same_show'] );
        $this->assertSame( '', $d['similar_same_count'] );
        $this->assertSame( 'Σχετικά άρθρα από την ίδια διαβούλευση', $d['similar_same_header_text'] );
        $this->assertSame( '', $d['similar_same_min_percentile'] );
        $this->assertSame( array(), $d['similar_exclude_prefixes'] );
    }

    public function test_background_post_types_keeps_registered_only_and_drops_inline_type() {
        register_post_type( 'ogd_article', array( 'public' => true ) );
        $s = AI4D_Topics_Settings::sanitize( array( 'background_post_types' => array( 'ogd_article', 'post', 'nope' ) ) );
        $this->assertSame( array( 'ogd_article' ), $s['background_post_types'] );
    }

    private function store_unregistered_ogd_article(): void {
        update_option( 'ai4d_topics_settings', array( 'background_post_types' => array( 'ogd_article' ) ) );
        unregister_post_type( 'ogd_article' );
    }

    public function test_stored_background_type_is_kept_while_unregistered() {
        $this->store_unregistered_ogd_article();
        $s = AI4D_Topics_Settings::sanitize( array( 'background_post_types' => array( 'ogd_article', 'post' ) ) );
        $this->assertSame( array( 'ogd_article' ), $s['background_post_types'] );
    }

    public function test_stored_unregistered_background_type_is_dropped_when_unticked() {
        $this->store_unregistered_ogd_article();
        $s = AI4D_Topics_Settings::sanitize( array( 'background_post_types' => array() ) );
        $this->assertSame( array(), $s['background_post_types'] );
        $s = AI4D_Topics_Settings::sanitize( array() );
        $this->assertSame( array(), $s['background_post_types'] );
    }

    public function test_never_stored_unregistered_background_type_is_dropped() {
        $this->store_unregistered_ogd_article();
        $s = AI4D_Topics_Settings::sanitize( array( 'background_post_types' => array( 'ogd_article', 'other_gone' ) ) );
        $this->assertSame( array( 'ogd_article' ), $s['background_post_types'] );
    }

    public function test_processed_types_still_excludes_unregistered_stored_type() {
        $this->store_unregistered_ogd_article();
        $this->assertNotContains( 'ogd_article', AI4D_Topics_Settings::processed_types() );
    }

    public function test_skip_titles_from_textarea() {
        $s = AI4D_Topics_Settings::sanitize( array( 'skip_titles' => "Γενικές Παρατηρήσεις\r\n\r\n  Γενικά σχόλια \n" ) );
        $this->assertSame( array( 'Γενικές Παρατηρήσεις', 'Γενικά σχόλια' ), $s['skip_titles'] );
    }

    public function test_skip_titles_array_is_deduped() {
        $s = AI4D_Topics_Settings::sanitize( array( 'skip_titles' => array( 'A', ' A ', '', 'B' ) ) );
        $this->assertSame( array( 'A', 'B' ), $s['skip_titles'] );
    }

    public function test_count_sanitize() {
        foreach ( array( 'similar_count', 'similar_same_count' ) as $key ) {
            $this->assertSame( '', AI4D_Topics_Settings::sanitize( array( $key => '' ) )[ $key ], $key );
            $this->assertSame( '', AI4D_Topics_Settings::sanitize( array( $key => ' ' ) )[ $key ], $key );
            $this->assertSame( 1, AI4D_Topics_Settings::sanitize( array( $key => '0' ) )[ $key ], $key );
            $this->assertSame( 5, AI4D_Topics_Settings::sanitize( array( $key => 9 ) )[ $key ], $key );
            $this->assertSame( 4, AI4D_Topics_Settings::sanitize( array( $key => ' 4 ' ) )[ $key ], $key );
            $this->assertSame( '', AI4D_Topics_Settings::sanitize( array( $key => 'x' ) )[ $key ], $key );
            $this->assertSame( '', AI4D_Topics_Settings::sanitize( array( $key => array() ) )[ $key ], $key );
        }
    }

    public function test_similar_limit() {
        $f = array( 'AI4D_Topics_Settings', 'similar_limit' );
        $this->assertSame( 3, $f( array( 'similar_count' => 3 ), 'other' ) );
        $this->assertSame( 3, $f( array( 'similar_count' => '3' ), 'other' ) );
        $this->assertSame( 3, $f( array( 'similar_count' => '' ), 'other' ) );
        $this->assertSame( 3, $f( array(), 'other' ) );
        $this->assertSame( 1, $f( array( 'similar_count' => 0 ), 'other' ) );
        $this->assertSame( 5, $f( array( 'similar_count' => 7 ), 'other' ) );
        $this->assertSame( 3, $f( array( 'similar_count' => 'abc' ), 'other' ) );
        $this->assertSame( 2, $f( array( 'similar_same_count' => '' ), 'same' ) );
        $this->assertSame( 2, $f( array(), 'same' ) );
        $this->assertSame( 4, $f( array( 'similar_same_count' => 4 ), 'same' ) );
    }

    public function test_same_percentile_sanitize() {
        $this->assertSame( '99', AI4D_Topics_Settings::sanitize( array( 'similar_same_min_percentile' => '99' ) )['similar_same_min_percentile'] );
        $this->assertSame( '', AI4D_Topics_Settings::sanitize( array( 'similar_same_min_percentile' => '98' ) )['similar_same_min_percentile'] );
        $this->assertSame( '', AI4D_Topics_Settings::sanitize( array( 'similar_same_min_percentile' => array() ) )['similar_same_min_percentile'] );
    }

    public function test_same_switch_and_header() {
        $s = AI4D_Topics_Settings::sanitize( array( 'similar_same_show' => '1', 'similar_same_header_text' => '<b>Α</b>' ) );
        $this->assertTrue( $s['similar_same_show'] );
        $this->assertSame( 'Α', $s['similar_same_header_text'] );
    }

    public function test_exclude_prefixes_sanitize() {
        $s = AI4D_Topics_Settings::sanitize( array( 'similar_exclude_prefixes' => "ΜΕΡΟΣ\n\n ΚΕΦΑΛΑΙΟ \nΜΕΡΟΣ" ) );
        $this->assertSame( array( 'ΜΕΡΟΣ', 'ΚΕΦΑΛΑΙΟ' ), $s['similar_exclude_prefixes'] );
    }

    public function test_has_excluded_prefix() {
        $s = array( 'similar_exclude_prefixes' => array( 'ΜΕΡΟΣ', 'κεφάλαιο' ) );
        foreach ( array( 'ΜΕΡΟΣ Ζ’', 'Μέρος Α', 'ΜΕΡΟΣ', 'Μέρος: Γενικές', 'ΚΕΦΑΛΑΙΟ Α’ Σκοπός', 'Κεφάλαιο εταιρείας' ) as $t ) {
            $this->assertTrue( AI4D_Topics_Settings::has_excluded_prefix( $t, $s ), $t );
        }
        foreach ( array( 'Μεροσκόπηση', 'Κεφαλαιοποίηση κερδών', 'Άρθρο 1 ΜΕΡΟΣ', '' ) as $t ) {
            $this->assertFalse( AI4D_Topics_Settings::has_excluded_prefix( $t, $s ), $t );
        }
        foreach ( array( 'ΜΕΡΟΣ Ζ’', 'Μέρος Α', '' ) as $t ) {
            $this->assertFalse( AI4D_Topics_Settings::has_excluded_prefix( $t, array( 'similar_exclude_prefixes' => array() ) ), $t );
            $this->assertFalse( AI4D_Topics_Settings::has_excluded_prefix( $t, array() ), $t );
        }
        $this->assertFalse( AI4D_Topics_Settings::has_excluded_prefix( '“Τίτλος”', array( 'similar_exclude_prefixes' => array( '  ' ) ) ) );
    }

    public function test_similar_min_percentile_whitelist() {
        $this->assertSame( '95', AI4D_Topics_Settings::sanitize( array( 'similar_min_percentile' => '95' ) )['similar_min_percentile'] );
        $this->assertSame( '', AI4D_Topics_Settings::sanitize( array( 'similar_min_percentile' => '97' ) )['similar_min_percentile'] );
        $this->assertSame( '99.9', AI4D_Topics_Settings::sanitize( array( 'similar_min_percentile' => 99.9 ) )['similar_min_percentile'] );
    }

    public function test_consultation_tag_sanitised() {
        $this->assertSame( 'deliberation', AI4D_Topics_Settings::sanitize( array( 'consultation_tag' => ' Deliberation ' ) )['consultation_tag'] );
        $this->assertSame( 'deliberation', AI4D_Topics_Settings::sanitize( array( 'consultation_tag' => '' ) )['consultation_tag'] );
    }

    public function test_similar_header_text_is_plain_text() {
        $s = AI4D_Topics_Settings::sanitize( array( 'similar_header_text' => '<b>Related</b> ones' ) );
        $this->assertSame( 'Related ones', $s['similar_header_text'] );
    }

    public function test_runner_active() {
        register_post_type( 'ogd_article', array( 'public' => true ) );
        $this->assertFalse( AI4D_Topics_Settings::runner_active() );
        foreach ( array( 'send_groups', 'send_titles', 'similar_show' ) as $key ) {
            $this->assertTrue( AI4D_Topics_Settings::runner_active( array_merge( ( new AI4D_Topics_Settings() )->defaults(), array( $key => true ) ) ), $key );
        }
        $this->assertTrue( AI4D_Topics_Settings::runner_active( array_merge( ( new AI4D_Topics_Settings() )->defaults(), array( 'background_post_types' => array( 'ogd_article' ) ) ) ) );
        update_option( 'ai4d_topics_settings', array( 'send_titles' => true ) );
        $this->assertTrue( AI4D_Topics_Settings::runner_active() );
    }

    public function test_processed_types() {
        register_post_type( 'ogd_article', array( 'public' => true ) );
        update_option( 'ai4d_topics_settings', array( 'post_type' => 'post', 'background_post_types' => array( 'ogd_article' ) ) );
        $this->assertSame( array( 'post', 'ogd_article' ), AI4D_Topics_Settings::processed_types() );

        unregister_post_type( 'ogd_article' );
        $this->assertSame( array( 'post' ), AI4D_Topics_Settings::processed_types() );
        $this->assertSame( array( 'ogd_article' ), get_option( 'ai4d_topics_settings' )['background_post_types'] );
    }

    public function test_skip_title_matches_greek_caps_without_accents_and_odd_spaces() {
        $settings = array_merge( ( new AI4D_Topics_Settings() )->defaults(), array( 'skip_titles' => array( 'Γενικές Παρατηρήσεις' ) ) );
        $this->assertTrue( AI4D_Topics_Settings::is_skip_title( 'ΓΕΝΙΚΕΣ ΠΑΡΑΤΗΡΗΣΕΙΣ', $settings ) );
        $this->assertTrue( AI4D_Topics_Settings::is_skip_title( "Γενικές&nbsp;Παρατηρήσεις ", $settings ) );
        $this->assertTrue( AI4D_Topics_Settings::is_skip_title( 'γενικές  παρατηρήσεις', $settings ) );
        $this->assertFalse( AI4D_Topics_Settings::is_skip_title( 'Γενικές Παρατηρήσεις 2', $settings ) );
        $this->assertFalse( AI4D_Topics_Settings::is_skip_title( '', $settings ) );

        // ΐ / ΰ decompose under case folding; decomposed (NFD) input must match too.
        $settings['skip_titles'] = array( 'Μαΐου' );
        $this->assertTrue( AI4D_Topics_Settings::is_skip_title( 'ΜΑΙΟΥ', $settings ) );
        $this->assertTrue( AI4D_Topics_Settings::is_skip_title( 'ΜΑΪΟΥ', $settings ) );
        $this->assertTrue( AI4D_Topics_Settings::is_skip_title( "Μαι\u{0308}\u{0301}ου", $settings ) );
    }

    public function test_sanitize_drops_unknown_keys_still() {
        $s = AI4D_Topics_Settings::sanitize( array( 'bogus' => 1, 'send_groups' => '1', 'toolkit_key_clear' => '1' ) );
        $this->assertArrayNotHasKey( 'bogus', $s );
        $this->assertArrayNotHasKey( 'toolkit_key_clear', $s );
        $this->assertSame( true, $s['send_groups'] );
        $this->assertSame( array_keys( ( new AI4D_Topics_Settings() )->defaults() ), array_keys( $s ) );
    }

    public function test_parent_page_default() {
        $this->assertSame( 0, AI4D_Topics_Settings::get_all()['consultation_parent_page'] );
    }

    public function test_parent_page_sanitize() {
        $pub   = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
        $draft = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
        $post  = self::factory()->post->create( array( 'post_type' => 'post' ) );
        $this->assertSame( $pub, AI4D_Topics_Settings::sanitize( array( 'consultation_parent_page' => (string) $pub ) )['consultation_parent_page'] );
        $this->assertSame( $draft, AI4D_Topics_Settings::sanitize( array( 'consultation_parent_page' => (string) $draft ) )['consultation_parent_page'] );
        foreach ( array( (string) $post, '-264', 'x', array(), '0', '999999' ) as $bad ) {
            $this->assertSame( 0, AI4D_Topics_Settings::sanitize( array( 'consultation_parent_page' => $bad ) )['consultation_parent_page'] );
        }
    }

    public function test_parent_page_stored_kept() {
        $draft = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
        update_option( 'ai4d_topics_settings', array( 'consultation_parent_page' => $draft ) );
        $out = AI4D_Topics_Settings::sanitize( array( 'consultation_parent_page' => (string) $draft, 'display_top_n' => 7 ) );
        $this->assertSame( $draft, $out['consultation_parent_page'] );
        $this->assertSame( 7, $out['display_top_n'] );

        update_option( 'ai4d_topics_settings', array( 'consultation_parent_page' => 999999 ) );
        $this->assertSame( 999999, AI4D_Topics_Settings::sanitize( array( 'consultation_parent_page' => '999999' ) )['consultation_parent_page'] );
        $this->assertSame( 0, AI4D_Topics_Settings::sanitize( array( 'consultation_parent_page' => '999998' ) )['consultation_parent_page'] );
    }

    public function test_parent_page_first_save_through_wordpress() {
        delete_option( 'ai4d_topics_settings' );
        register_setting( 'ai4d_topics_settings_group', 'ai4d_topics_settings', array( 'sanitize_callback' => array( 'AI4D_Topics_Settings', 'sanitize' ) ) );
        $page = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
        update_option( 'ai4d_topics_settings', array( 'consultation_parent_page' => $page ) );
        $this->assertSame( $page, get_option( 'ai4d_topics_settings' )['consultation_parent_page'] );
    }

    public function test_consultation_parent_helper() {
        $page = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish' ) );
        update_option( 'ai4d_topics_settings', array( 'consultation_parent_page' => $page, 'post_type' => 'post' ) );
        $this->assertSame( $page, AI4D_Topics_Settings::consultation_parent() );
        update_option( 'ai4d_topics_settings', array( 'consultation_parent_page' => $page, 'post_type' => 'page' ) );
        $this->assertSame( 0, AI4D_Topics_Settings::consultation_parent() );
        update_option( 'ai4d_topics_settings', array( 'consultation_parent_page' => $page, 'background_post_types' => array( 'page' ) ) );
        $this->assertSame( 0, AI4D_Topics_Settings::consultation_parent() );
        update_option( 'ai4d_topics_settings', array( 'consultation_parent_page' => 0 ) );
        $this->assertSame( 0, AI4D_Topics_Settings::consultation_parent() );
    }
}
