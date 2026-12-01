<?php
class Test_Similar_Render extends AI4D_Topics_Test_Case {

    private $requested = array();
    private $opengov_style = null;
    private $core_gallery = null;

    public function setUp(): void {
        parent::setUp();
        register_post_type( 'ogd_deliberation', array( 'public' => true, 'hierarchical' => true ) );
        register_post_type( 'ogd_article', array( 'public' => true, 'hierarchical' => true ) );
        $this->requested = array();
        global $shortcode_tags;
        $this->core_gallery = $shortcode_tags['gallery'] ?? null;
        add_filter( 'pre_http_request', array( $this, 'record_http' ), 10, 3 );
        $this->settings( array() );
        set_transient( 'ai4d_topics_taxonomy', array(
            'payload' => array( 'topics' => array( array( 'slug' => 'env', 'label' => 'Περιβάλλον' ) ) ),
            'etag'    => 'x',
        ), HOUR_IN_SECONDS );
    }

    public function tearDown(): void {
        remove_filter( 'pre_http_request', array( $this, 'record_http' ), 10 );
        if ( $this->opengov_style ) {
            remove_filter( 'the_content', $this->opengov_style, 10 );
            $this->opengov_style = null;
        }
        remove_shortcode( 'ai4d_test' );
        remove_shortcode( 'gallery' );
        if ( $this->core_gallery ) {
            add_shortcode( 'gallery', $this->core_gallery );
        }
        unregister_post_type( 'ogd_article' );
        unregister_post_type( 'ogd_deliberation' );
        delete_option( 'ai4d_topics_settings' );
        delete_transient( 'ai4d_topics_taxonomy' );
        unset( $GLOBALS['post'] );
        parent::tearDown();
    }

    public function record_http( $pre, $args, $url ) {
        $this->requested[] = $url;
        return new WP_Error( 'http_request_failed', 'recorded' );
    }

    private function settings( array $extra ): void {
        update_option( 'ai4d_topics_settings', array_merge( array(
            'similar_show'          => true,
            'send_groups'           => true,
            'similar_count'         => 3,
            'background_post_types' => array( 'ogd_article' ),
        ), $extra ) );
    }

    private function enter_main_loop( int $post_id ): void {
        $this->go_to( get_permalink( $post_id ) );
        $GLOBALS['wp_query']->the_post();
    }

    private function article( array $args = array() ): int {
        return $this->factory->post->create( array_merge( array(
            'post_status'  => 'publish',
            'post_type'    => 'post',
            'post_content' => 'Some body text.',
        ), $args ) );
    }

    private function consultation( string $title = 'Διαβούλευση Α' ): int {
        return $this->factory->post->create( array(
            'post_type' => 'ogd_deliberation', 'post_status' => 'publish', 'post_title' => $title,
        ) );
    }

    private function store( int $post_id, array $items, $threshold = 0.5 ): void {
        update_post_meta( $post_id, '_ai4d_similar', wp_json_encode( array(
            'fetched_at'             => time(),
            'profile'                => 'p',
            'threshold'              => $threshold,
            'source_standard_clause' => null,
            'items'                  => $items,
        ) ) );
    }

    private function item( int $id, $group = null ): array {
        return array( 'id' => $id, 'score' => 0.9, 'group' => $group === null ? null : (string) $group );
    }

    private function render_similar( int $post_id ): string {
        $this->enter_main_loop( $post_id );
        $r = new AI4D_Topics_Renderer();
        return $r->build_similar_html( get_post( $post_id ), AI4D_Topics_Settings::get_all() );
    }

    // ----- hidden -----

    public function test_hidden_when_switch_off() {
        $this->settings( array( 'similar_show' => false ) );
        $other = $this->article();
        $main  = $this->article();
        $this->store( $main, array( $this->item( $other ) ) );
        $this->enter_main_loop( $main );
        $out = ( new AI4D_Topics_Renderer() )->filter_content( '<p>x</p>' );
        $this->assertStringNotContainsString( 'ai4d-similar-block', $out );
        $this->assertSame( '', $this->render_similar( $main ) );
    }

    public function test_hidden_when_send_groups_off_in_both_render_paths() {
        $other = $this->article();
        $main  = $this->article();
        $this->store( $main, array( $this->item( $other ) ) );
        $this->assertStringContainsString( 'ai4d-similar-block', $this->render_similar( $main ) );

        $this->settings( array( 'send_groups' => false ) );
        $this->assertSame( '', $this->render_similar( $main ) );
        $out = ( new AI4D_Topics_Renderer() )->filter_content( '<p>x</p>' );
        $this->assertStringNotContainsString( 'ai4d-similar-block', $out );

        $bg = $this->article( array( 'post_type' => 'ogd_article' ) );
        $this->store( $bg, array( $this->item( $other ) ) );
        $this->enter_main_loop( $bg );
        $out = apply_filters( 'the_content', 'Body text.' );
        $this->assertStringNotContainsString( 'ai4d-similar-block', $out );

        $this->settings( array( 'send_groups' => true ) );
        $this->enter_main_loop( $bg );
        $this->assertStringContainsString( 'ai4d-similar-block', apply_filters( 'the_content', 'Body text.' ) );
    }

    public function test_ogd_article_content_unchanged_with_no_background_types() {
        $other = $this->article();
        $main  = $this->article( array( 'post_type' => 'ogd_article' ) );
        $this->store( $main, array( $this->item( $other ) ) );
        update_post_meta( $main, '_ai4d_topics', wp_json_encode( array(
            array( 'slug' => 'env', 'score' => 3.0, 'kind' => 'parent' ),
        ) ) );
        $this->settings( array( 'background_post_types' => array() ) );
        $this->enter_main_loop( $main );
        $this->assertSame( wpautop( 'Body text.' ), apply_filters( 'the_content', 'Body text.' ) );
    }

    public function test_hidden_when_no_meta() {
        $main = $this->article();
        $this->assertSame( '', $this->render_similar( $main ) );
    }

    public function test_hidden_when_threshold_null() {
        $other = $this->article();
        $main  = $this->article();
        $this->store( $main, array( $this->item( $other ) ), null );
        $this->assertSame( '', $this->render_similar( $main ) );
    }

    public function test_hidden_when_all_items_filtered() {
        $draft = $this->article( array( 'post_status' => 'draft' ) );
        $main  = $this->article();
        $this->store( $main, array( $this->item( $draft ), $this->item( 999999 ) ) );
        $this->enter_main_loop( $main );
        $out = ( new AI4D_Topics_Renderer() )->filter_content( '<p>x</p>' );
        $this->assertStringNotContainsString( 'ai4d-similar-block', $out );
        $this->assertSame( '<p>x</p>', $out );
    }

    // ----- filtering -----

    public function test_filters_deleted_unpublished_password_other_type_current_skip_title_empty_body() {
        $this->settings( array( 'skip_titles' => array( 'Γενικές Παρατηρήσεις' ) ) );
        $main    = $this->article();
        $good    = $this->article( array( 'post_title' => 'GOOD ITEM' ) );
        $draft   = $this->article( array( 'post_status' => 'draft', 'post_title' => 'DRAFT ITEM' ) );
        $pw      = $this->article( array( 'post_password' => 'secret', 'post_title' => 'PW ITEM' ) );
        $page    = $this->article( array( 'post_type' => 'page', 'post_title' => 'PAGE ITEM' ) );
        $skip    = $this->article( array( 'post_title' => 'ΓΕΝΙΚΕΣ ΠΑΡΑΤΗΡΗΣΕΙΣ' ) );
        $empty   = $this->article( array( 'post_content' => '[gallery] <br>  ', 'post_title' => 'EMPTY ITEM' ) );
        $deleted = $this->article( array( 'post_title' => 'DELETED ITEM' ) );
        wp_delete_post( $deleted, true );
        $this->store( $main, array(
            $this->item( $draft ), $this->item( $pw ), $this->item( $page ), $this->item( $skip ),
            $this->item( $empty ), $this->item( $deleted ), $this->item( $main ), $this->item( $good ),
        ) );
        $html = $this->render_similar( $main );
        $this->assertStringContainsString( 'GOOD ITEM', $html );
        $this->assertSame( 1, substr_count( $html, '<li' ), $html );
        foreach ( array( 'DRAFT', 'PW ITEM', 'PAGE ITEM', 'ΠΑΡΑΤΗΡΗΣΕΙΣ', 'EMPTY ITEM', 'DELETED' ) as $needle ) {
            $this->assertStringNotContainsString( $needle, $html );
        }
    }

    public function test_item_in_current_consultation_is_filtered() {
        $c1    = $this->consultation( 'Διαβούλευση ΕΝΑ' );
        $c2    = $this->consultation( 'Διαβούλευση ΔΥΟ' );
        $main  = $this->article();
        $same  = $this->article( array( 'post_title' => 'SAME GROUP' ) );
        $other = $this->article( array( 'post_title' => 'OTHER GROUP' ) );
        update_post_meta( $main, '_ai4d_group', (string) $c1 );
        update_post_meta( $same, '_ai4d_group', (string) $c1 );
        update_post_meta( $other, '_ai4d_group', (string) $c2 );
        // The stored group of the item is stale: it says c2.
        $this->store( $main, array( $this->item( $same, $c2 ), $this->item( $other, $c2 ) ) );
        $html = $this->render_similar( $main );
        $this->assertStringNotContainsString( 'SAME GROUP', $html );
        $this->assertStringContainsString( 'OTHER GROUP', $html );
    }

    public function test_count_limit() {
        $this->settings( array( 'similar_count' => 3 ) );
        $main  = $this->article();
        $items = array();
        for ( $i = 0; $i < 8; $i++ ) {
            $items[] = $this->item( $this->article() );
        }
        $this->store( $main, $items );
        $this->assertSame( 3, substr_count( $this->render_similar( $main ), '<li' ) );
    }

    public function test_count_empty_means_three() {
        $this->settings( array( 'similar_count' => '' ) );
        $main  = $this->article();
        $items = array();
        for ( $i = 0; $i < 4; $i++ ) {
            $items[] = $this->item( $this->article() );
        }
        $this->store( $main, $items );
        $this->assertSame( 3, substr_count( $this->render_similar( $main ), '<li' ) );
    }

    // ----- markup -----

    public function test_item_markup() {
        $c      = $this->consultation( 'Η διαβούλευση' );
        $gone   = $this->consultation( 'Draft consultation' );
        wp_update_post( array( 'ID' => $gone, 'post_status' => 'draft' ) );
        $main   = $this->article();
        $a      = $this->article( array( 'post_title' => 'Άρθρο Α' ) );
        $b      = $this->article( array( 'post_title' => 'Άρθρο Β' ) );
        $c3     = $this->article( array( 'post_title' => 'Άρθρο Γ' ) );
        $this->settings( array( 'similar_count' => 5 ) );
        $this->store( $main, array( $this->item( $a, $c ), $this->item( $b, $gone ), $this->item( $c3, 987654 ) ) );
        $html = $this->render_similar( $main );
        $this->assertStringContainsString( '<a href="' . esc_url( get_permalink( $a ) ) . '">Άρθρο Α</a>', $html );
        $this->assertSame( 1, substr_count( $html, 'Διαβούλευση: ' ) );
        $this->assertStringContainsString( 'Διαβούλευση: Η διαβούλευση', $html );
        $this->assertStringNotContainsString( 'Draft consultation', $html );
    }

    public function test_heading_and_disclosure() {
        $other = $this->article();
        $main  = $this->article();
        $this->store( $main, array( $this->item( $other ) ) );
        $html = $this->render_similar( $main );
        $this->assertStringContainsString(
            '<h3 class="ai4d-topics-header">Σχετικά άρθρα από άλλες διαβουλεύσεις <span class="ai4d-topics-ai-disclosure">AI-generated</span></h3>',
            $html
        );
        $this->assertStringContainsString( 'class="ai4d-similar-block"', $html );
    }

    public function test_escaping() {
        global $wpdb;
        $other = $this->article();
        $wpdb->update( $wpdb->posts, array( 'post_title' => 'T <script>alert(1)</script>' ), array( 'ID' => $other ) );
        clean_post_cache( $other );
        $main  = $this->article();
        $this->store( $main, array( $this->item( $other ) ) );
        $html = $this->render_similar( $main );
        $this->assertStringNotContainsString( '<script>', $html );
        $this->assertStringContainsString( '&lt;script&gt;', $html );
    }

    public function test_no_http_during_render() {
        $other = $this->article();
        $main  = $this->article( array( 'post_type' => 'ogd_article' ) );
        $this->store( $main, array( $this->item( $other ) ) );
        update_post_meta( $main, '_ai4d_topics', wp_json_encode( array(
            array( 'slug' => 'env', 'score' => 3.0, 'kind' => 'parent' ),
        ) ) );
        delete_transient( 'ai4d_topics_taxonomy' );
        $this->requested = array();
        $this->enter_main_loop( $main );
        apply_filters( 'the_content', 'Body text.' );
        $this->assertSame( array(), $this->requested );
    }

    // ----- placement -----

    private function topics_meta( int $id ): void {
        update_post_meta( $id, '_ai4d_topics', wp_json_encode( array(
            array( 'slug' => 'env', 'score' => 3.0, 'kind' => 'parent' ),
        ) ) );
    }

    public function test_post_order_topics_content_similar() {
        $other = $this->article( array( 'post_title' => 'SIMILAR_ITEM' ) );
        $main  = $this->article();
        $this->topics_meta( $main );
        $this->store( $main, array( $this->item( $other ) ) );
        $this->enter_main_loop( $main );
        $out = apply_filters( 'the_content', 'BODY_TEXT' );
        $t = strpos( $out, 'ai4d-topics-block' );
        $b = strpos( $out, 'BODY_TEXT' );
        $s = strpos( $out, 'ai4d-similar-block' );
        $this->assertNotFalse( $t );
        $this->assertNotFalse( $s );
        $this->assertTrue( $t < $b && $b < $s, $out );
    }

    public function test_ogd_article_order_with_opengov_style_filter() {
        $this->opengov_style = function ( $c ) {
            if ( in_the_loop() && is_main_query() ) {
                return '<nav>N</nav>' . $c . '<h2>N σχόλια</h2>';
            }
            return $c;
        };
        add_filter( 'the_content', $this->opengov_style, 10 );
        $other = $this->article( array( 'post_title' => 'SIMILAR_ITEM' ) );
        $main  = $this->article( array( 'post_type' => 'ogd_article' ) );
        $this->topics_meta( $main );
        $this->store( $main, array( $this->item( $other ) ) );
        $this->enter_main_loop( $main );
        $out = apply_filters( 'the_content', 'BODY_TEXT' );
        $nav = strpos( $out, '<nav>' );
        $top = strpos( $out, 'ai4d-topics-block' );
        $txt = strpos( $out, 'BODY_TEXT' );
        $sim = strpos( $out, 'ai4d-similar-block' );
        $com = strpos( $out, 'σχόλια' );
        $this->assertNotFalse( $top );
        $this->assertNotFalse( $sim );
        $this->assertTrue( $nav < $top && $top < $txt && $txt < $sim && $sim < $com, $out );
        $this->assertSame( 1, substr_count( $out, 'ai4d-topics-block' ) );
        $this->assertSame( 1, substr_count( $out, 'ai4d-similar-block' ) );
    }

    public function test_brackets_render_literally_on_one_line() {
        add_shortcode( 'gallery', function () { return 'SHORTCODE_RAN'; } );
        $other = $this->article( array( 'post_title' => 'Άρθρο [gallery] 1' ) );
        $main  = $this->article( array( 'post_type' => 'ogd_article' ) );
        $this->topics_meta( $main );
        $this->store( $main, array( $this->item( $other ) ) );
        $this->enter_main_loop( $main );
        $out = apply_filters( 'the_content', "First paragraph.\n\nSecond paragraph." );
        $start = strpos( $out, 'ai4d-similar-block' );
        $this->assertNotFalse( $start );
        $block = substr( $out, $start );
        $this->assertStringNotContainsString( 'SHORTCODE_RAN', $out );
        $this->assertTrue(
            strpos( $out, 'Άρθρο &#91;gallery&#93; 1' ) !== false || strpos( $out, 'Άρθρο [gallery] 1' ) !== false,
            $out
        );
        $this->assertStringNotContainsString( '<br', $block );
        $ts = strpos( $out, 'ai4d-topics-block' );
        $this->assertStringNotContainsString( '<br', substr( $out, $ts, strpos( $out, 'First paragraph' ) - $ts ) );
    }

    public function test_query_loop_item_on_single_page_gets_no_block() {
        $a = $this->article( array( 'post_type' => 'ogd_article' ) );
        $b = $this->article( array( 'post_type' => 'ogd_article' ) );
        $other = $this->article();
        $this->topics_meta( $b );
        $this->store( $b, array( $this->item( $other ) ) );
        $this->enter_main_loop( $a );
        $GLOBALS['post'] = get_post( $b );
        $out = apply_filters( 'the_content', 'Body B.' );
        $this->assertStringNotContainsString( 'ai4d-similar-block', $out );
        $this->assertStringNotContainsString( 'ai4d-topics-block', $out );
    }

    public function test_article_text_untouched_on_background_type() {
        add_shortcode( 'ai4d_test', function () { return 'TEST_SC_OUTPUT'; } );
        $other = $this->article();
        $main  = $this->article( array( 'post_type' => 'ogd_article' ) );
        $this->topics_meta( $main );
        $this->store( $main, array( $this->item( $other ) ) );
        $this->enter_main_loop( $main );
        $out = apply_filters( 'the_content', "Para one.\n\nPara two [ai4d_test]." );
        $this->assertStringContainsString( '<p>Para one.</p>', $out );
        $this->assertStringContainsString( 'TEST_SC_OUTPUT', $out );
        $this->assertGreaterThanOrEqual( 2, substr_count( $out, '<p>' ) );
        $this->assertStringContainsString( 'Para two TEST_SC_OUTPUT.</p>', $out );
    }
}
