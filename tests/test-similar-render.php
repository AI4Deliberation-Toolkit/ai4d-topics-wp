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

    private function store( int $post_id, array $items, $threshold = 0.5, ?array $same = null ): void {
        $value = array(
            'fetched_at'             => time(),
            'profile'                => 'p',
            'threshold'              => $threshold,
            'source_standard_clause' => null,
            'items'                  => $items,
        );
        if ( $same !== null ) {
            $value['same'] = $same;
        }
        update_post_meta( $post_id, '_ai4d_similar', wp_json_encode( $value ) );
    }

    /** A stored "same" part: $items are post IDs, all in $group. */
    private function same( $group, array $ids, array $neighbours = array(), $threshold = 0.6 ): array {
        $items = array();
        foreach ( $ids as $id ) {
            $items[] = array( 'id' => $id, 'score' => 0.8, 'group' => (string) $group );
        }
        return array(
            'fetched_at' => time(),
            'group'      => (string) $group,
            'threshold'  => $threshold,
            'items'      => $items,
            'neighbours' => $neighbours,
        );
    }

    /** An article in consultation $group (live _ai4d_group set). */
    private function grouped( $group, string $title, array $args = array() ): int {
        $id = $this->article( array_merge( array( 'post_title' => $title ), $args ) );
        update_post_meta( $id, '_ai4d_group', (string) $group );
        return $id;
    }

    private function li( int $id, $group = null ): string {
        $html = '<li class="ai4d-similar-item"><a href="' . esc_url( get_permalink( $id ) ) . '">'
              . esc_html( get_the_title( $id ) ) . '</a>';
        if ( $group !== null ) {
            $html .= '<span class="ai4d-similar-consultation">Διαβούλευση: ' . esc_html( get_the_title( $group ) ) . '</span>';
        }
        return $html . '</li>';
    }

    // ----- pins (written first, passed on 0.2.1 code) -----

    public function test_switch_off_markup_unchanged() {
        $c1   = $this->consultation( 'Διαβούλευση ΕΝΑ' );
        $c2   = $this->consultation( 'Διαβούλευση ΔΥΟ' );
        $c3   = $this->consultation( 'Διαβούλευση ΤΡΙΑ' );
        $main = $this->grouped( $c3, 'MAIN' );
        $a    = $this->grouped( $c1, 'Άρθρο Α' );
        $b    = $this->grouped( $c2, 'Άρθρο Β' );
        $sib  = $this->grouped( $c3, 'Άρθρο ίδιας' );
        $this->store( $main, array( $this->item( $a, $c1 ), $this->item( $b, $c2 ) ) );
        $expected = '<div class="ai4d-similar-block">'
            . '<h3 class="ai4d-topics-header">Σχετικά άρθρα από άλλες διαβουλεύσεις <span class="ai4d-topics-ai-disclosure">AI-generated</span></h3>'
            . '<ul class="ai4d-similar-list">'
            . '<li class="ai4d-similar-item"><a href="' . esc_url( get_permalink( $a ) ) . '">Άρθρο Α</a>'
            . '<span class="ai4d-similar-consultation">Διαβούλευση: Διαβούλευση ΕΝΑ</span></li>'
            . '<li class="ai4d-similar-item"><a href="' . esc_url( get_permalink( $b ) ) . '">Άρθρο Β</a>'
            . '<span class="ai4d-similar-consultation">Διαβούλευση: Διαβούλευση ΔΥΟ</span></li>'
            . '</ul></div>';
        $this->assertSame( $expected, $this->render_similar( $main ) );

        // A stored "same" part changes nothing while the switch is off.
        $this->store( $main, array( $this->item( $a, $c1 ), $this->item( $b, $c2 ) ), 0.5, $this->same( $c3, array( $sib ) ) );
        $this->assertSame( $expected, $this->render_similar( $main ) );
    }

    public function test_upgrade_nothing_rendered() {
        $this->settings( array( 'similar_show' => false, 'similar_same_show' => true ) );
        $c1   = $this->consultation( 'Διαβούλευση ΕΝΑ' );
        $c3   = $this->consultation( 'Διαβούλευση ΤΡΙΑ' );
        $main = $this->grouped( $c3, 'MAIN' );
        $a    = $this->grouped( $c1, 'Άρθρο Α' );
        $sib  = $this->grouped( $c3, 'Άρθρο ίδιας' );
        $this->store( $main, array( $this->item( $a, $c1 ) ), 0.5, $this->same( $c3, array( $sib ) ) );
        $this->requested = array();
        $this->assertSame( '', $this->render_similar( $main ) );
        $this->enter_main_loop( $main );
        $out = ( new AI4D_Topics_Renderer() )->filter_content( '<p>x</p>' );
        $this->assertSame( '<p>x</p>', $out );
        $this->assertSame( array(), $this->requested );
    }

    // ----- two sections (similar_same_show on) -----

    /** The inner HTML of one section ('same' | 'other'), or '' when absent. */
    private function section( string $html, string $which ): string {
        $start = strpos( $html, '<section class="ai4d-similar-section ai4d-similar-' . $which . '">' );
        if ( $start === false ) {
            return '';
        }
        $end = strpos( $html, '</section>', $start );
        return substr( $html, $start, $end - $start );
    }

    private function titles_in( string $html ): array {
        preg_match_all( '#<a href="[^"]*">([^<]*)</a>#u', $html, $m );
        return $m[1];
    }

    /** Main article in c3 with one sibling (same) and one other-consultation item. */
    private function two_section_fixture(): array {
        $c1   = $this->consultation( 'Διαβούλευση ΕΝΑ' );
        $c3   = $this->consultation( 'Διαβούλευση ΤΡΙΑ' );
        $main = $this->grouped( $c3, 'MAIN' );
        $a    = $this->grouped( $c1, 'Άρθρο Α' );
        $sib  = $this->grouped( $c3, 'Άρθρο ίδιας' );
        return array( $c1, $c3, $main, $a, $sib );
    }

    public function test_two_sections_order_and_markup() {
        $this->settings( array( 'similar_same_show' => true ) );
        list( $c1, $c3, $main, $a, $sib ) = $this->two_section_fixture();
        $this->store( $main, array( $this->item( $a, $c1 ) ), 0.5, $this->same( $c3, array( $sib ) ) );
        $disclosure = ' <span class="ai4d-topics-ai-disclosure">AI-generated</span></h3>';
        $expected = '<div class="ai4d-similar-block">'
            . '<section class="ai4d-similar-section ai4d-similar-same">'
            . '<h3 class="ai4d-topics-header">Σχετικά άρθρα από την ίδια διαβούλευση' . $disclosure
            . '<ul class="ai4d-similar-list">' . $this->li( $sib ) . '</ul></section>'
            . '<section class="ai4d-similar-section ai4d-similar-other">'
            . '<h3 class="ai4d-topics-header">Σχετικά άρθρα από άλλες διαβουλεύσεις' . $disclosure
            . '<ul class="ai4d-similar-list">' . $this->li( $a, $c1 ) . '</ul></section>'
            . '</div>';
        $this->requested = array();
        $html = $this->render_similar( $main );
        $this->assertSame( $expected, $html );
        $this->assertSame( array(), $this->requested );
        $this->assertStringNotContainsString( 'ai4d-similar-consultation', $this->section( $html, 'same' ) );
    }

    public function test_same_hidden_when_group_changed() {
        $this->settings( array( 'similar_same_show' => true ) );
        list( $c1, $c3, $main, $a, $sib ) = $this->two_section_fixture();
        $c4 = $this->consultation( 'Διαβούλευση ΤΕΣΣΕΡΑ' );
        update_post_meta( $main, '_ai4d_group', (string) $c4 );
        $this->store( $main, array( $this->item( $a, $c1 ) ), 0.5, $this->same( $c3, array( $sib ) ) );
        $html = $this->render_similar( $main );
        $this->assertSame( '', $this->section( $html, 'same' ) );
        $this->assertStringContainsString( 'Άρθρο Α', $this->section( $html, 'other' ) );
        $this->assertStringNotContainsString( 'Άρθρο ίδιας', $html );

        delete_post_meta( $main, '_ai4d_group' );
        $html = $this->render_similar( $main );
        $this->assertSame( '', $this->section( $html, 'same' ) );
        $this->assertNotSame( '', $this->section( $html, 'other' ) );
    }

    public function test_same_item_moved_consultation_skipped() {
        $this->settings( array( 'similar_same_show' => true ) );
        list( $c1, $c3, $main, $a, $sib ) = $this->two_section_fixture();
        $moved = $this->grouped( $c1, 'MOVED AWAY' );
        $this->store( $main, array(), 0.5, $this->same( $c3, array( $moved, $sib ) ) );
        $same = $this->section( $this->render_similar( $main ), 'same' );
        $this->assertSame( array( 'Άρθρο ίδιας' ), $this->titles_in( $same ) );
    }

    public function test_neighbours_skipped() {
        $this->settings( array( 'similar_same_show' => true ) );
        list( $c1, $c3, $main, $a, $sib ) = $this->two_section_fixture();
        $next = $this->grouped( $c3, 'NEXT ONE' );
        $prev = $this->grouped( $c3, 'PREV ONE' );
        $this->store( $main, array( $this->item( $a, $c1 ) ), 0.5,
            $this->same( $c3, array( $next, $sib, $prev ), array( $prev, $next ) ) );
        $same = $this->section( $this->render_similar( $main ), 'same' );
        $this->assertSame( array( 'Άρθρο ίδιας' ), $this->titles_in( $same ) );
    }

    public function test_only_match_is_neighbour() {
        $this->settings( array( 'similar_same_show' => true ) );
        list( $c1, $c3, $main, $a, $sib ) = $this->two_section_fixture();
        $this->store( $main, array( $this->item( $a, $c1 ) ), 0.5, $this->same( $c3, array( $sib ), array( $sib ) ) );
        $html = $this->render_similar( $main );
        $this->assertSame( '', $this->section( $html, 'same' ) );
        $this->assertSame( array( 'Άρθρο Α' ), $this->titles_in( $this->section( $html, 'other' ) ) );
        $this->assertStringStartsWith( '<div class="ai4d-similar-block"><section class="ai4d-similar-section ai4d-similar-other">', $html );
    }

    public function test_same_count_default_and_set() {
        $c3   = $this->consultation( 'Διαβούλευση ΤΡΙΑ' );
        $main = $this->grouped( $c3, 'MAIN' );
        $ids  = array();
        for ( $i = 1; $i <= 4; $i++ ) {
            $ids[] = $this->grouped( $c3, 'SIB ' . $i );
        }
        $this->store( $main, array(), 0.5, $this->same( $c3, $ids ) );

        $this->settings( array( 'similar_same_show' => true, 'similar_same_count' => '' ) );
        $this->assertSame( array( 'SIB 1', 'SIB 2' ), $this->titles_in( $this->section( $this->render_similar( $main ), 'same' ) ) );

        $this->settings( array( 'similar_same_show' => true, 'similar_same_count' => '3' ) );
        $this->assertSame( array( 'SIB 1', 'SIB 2', 'SIB 3' ), $this->titles_in( $this->section( $this->render_similar( $main ), 'same' ) ) );
    }

    public function test_other_count_default() {
        $this->settings( array( 'similar_same_show' => true, 'similar_count' => '' ) );
        $main  = $this->article();
        $items = array();
        for ( $i = 0; $i < 5; $i++ ) {
            $items[] = $this->item( $this->article() );
        }
        $this->store( $main, $items );
        $this->assertSame( 3, substr_count( $this->section( $this->render_similar( $main ), 'other' ), '<li' ) );
    }

    public function test_per_consultation_after_filters() {
        $g1   = $this->consultation( 'G1' );
        $g2   = $this->consultation( 'G2' );
        $main = $this->article( array( 'post_title' => 'MAIN' ) );
        $a    = $this->grouped( $g1, 'ΜΕΡΟΣ Ζ’' );
        $b    = $this->grouped( $g1, 'b' );
        $b2   = $this->grouped( $g1, 'b2' );
        $c    = $this->grouped( $g2, 'c' );
        $d    = $this->article( array( 'post_title' => 'd' ) );
        $e    = $this->article( array( 'post_title' => 'e' ) );
        $this->store( $main, array(
            $this->item( $a, $g1 ), $this->item( $b, $g1 ), $this->item( $b2, $g1 ),
            $this->item( $c, $g2 ), $this->item( $d ), $this->item( $e ),
        ) );
        // Plan decision 5: the same rules apply with the same-consultation switch off.
        foreach ( array( false, true ) as $two ) {
            $this->settings( array(
                'similar_same_show'        => $two,
                'similar_count'            => 5,
                'similar_exclude_prefixes' => array( 'ΜΕΡΟΣ' ),
            ) );
            $html = $this->render_similar( $main );
            $this->assertSame( array( 'b', 'c', 'd', 'e' ), $this->titles_in( $html ), $two ? 'switch on' : 'switch off' );
            $this->assertSame( $two, strpos( $html, '<section' ) !== false );
        }
    }

    public function test_prefix_only_in_other() {
        $this->settings( array( 'similar_same_show' => true, 'similar_exclude_prefixes' => array( 'ΜΕΡΟΣ' ) ) );
        list( $c1, $c3, $main, $a, $sib ) = $this->two_section_fixture();
        $part = $this->grouped( $c3, 'ΜΕΡΟΣ Α' );
        $this->store( $main, array( $this->item( $a, $c1 ) ), 0.5, $this->same( $c3, array( $part ) ) );
        $this->assertSame( array( 'ΜΕΡΟΣ Α' ), $this->titles_in( $this->section( $this->render_similar( $main ), 'same' ) ) );
    }

    public function test_duplicate_shown_once() {
        $this->settings( array( 'similar_same_show' => true, 'similar_count' => 1 ) );
        list( $c1, $c3, $main, $a, $sib ) = $this->two_section_fixture();
        // The other list's stored group for X is stale (c1); its live group is c3.
        $this->store( $main, array( $this->item( $sib, $c1 ), $this->item( $a, $c1 ) ), 0.5, $this->same( $c3, array( $sib ) ) );
        $html = $this->render_similar( $main );
        $this->assertSame( array( 'Άρθρο ίδιας' ), $this->titles_in( $this->section( $html, 'same' ) ) );
        $this->assertSame( array( 'Άρθρο Α' ), $this->titles_in( $this->section( $html, 'other' ) ) );
        $this->assertSame( 1, substr_count( $html, esc_url( get_permalink( $sib ) ) . '"' ) );

        $s = AI4D_Topics_Renderer::similar_sections( get_post( $main ), AI4D_Topics_Settings::get_all(), true );
        $this->assertSame( 'duplicate', $s['other']['rows'][0]['reason'] );
        $this->assertFalse( $s['other']['rows'][0]['shown'] );
        $this->assertNull( $s['other']['rows'][1]['reason'] );
        $this->assertTrue( $s['other']['rows'][1]['shown'] );
    }

    public function test_sections_ignore_show_switch() {
        list( $c1, $c3, $main, $a, $sib ) = $this->two_section_fixture();
        $this->store( $main, array( $this->item( $a, $c1 ) ), 0.5, $this->same( $c3, array( $sib ) ) );
        foreach ( array( array( 'similar_show' => false ), array( 'send_groups' => false ) ) as $off ) {
            $this->settings( array_merge( array( 'similar_same_show' => true ), $off ) );
            $this->assertSame( '', $this->render_similar( $main ) );
            $s = AI4D_Topics_Renderer::similar_sections( get_post( $main ), AI4D_Topics_Settings::get_all() );
            $this->assertTrue( $s['two'] );
            $this->assertTrue( $s['same']['shown'] );
            $this->assertTrue( $s['other']['shown'] );
            $this->assertSame( $sib, $s['same']['rows'][0]['post']->ID );
        }
    }

    public function test_thresholds_per_section() {
        list( $c1, $c3, $main, $a, $sib ) = $this->two_section_fixture();
        $this->store( $main, array( $this->item( $a, $c1 ) ), null, $this->same( $c3, array( $sib ), array(), 0.6 ) );

        $this->settings( array( 'similar_same_show' => true ) );
        $html = $this->render_similar( $main );
        $this->assertSame( array( 'Άρθρο ίδιας' ), $this->titles_in( $this->section( $html, 'same' ) ) );
        $this->assertSame( '', $this->section( $html, 'other' ) );
        $this->assertStringNotContainsString( 'Άρθρο Α', $html );

        $this->settings( array( 'similar_same_show' => false ) );
        $this->assertSame( '', $this->render_similar( $main ) );

        // And the other way round: no same threshold hides only the same section.
        $this->settings( array( 'similar_same_show' => true ) );
        $this->store( $main, array( $this->item( $a, $c1 ) ), 0.5, $this->same( $c3, array( $sib ), array(), null ) );
        $html = $this->render_similar( $main );
        $this->assertSame( '', $this->section( $html, 'same' ) );
        $this->assertSame( array( 'Άρθρο Α' ), $this->titles_in( $this->section( $html, 'other' ) ) );
    }

    public function test_old_value_without_same() {
        $this->settings( array( 'similar_same_show' => true, 'similar_count' => 3 ) );
        list( $c1, $c3, $main, $a, $sib ) = $this->two_section_fixture();
        $this->store( $main, array( $this->item( $a, $c1 ) ) );
        $html = $this->render_similar( $main );
        $this->assertSame(
            '<div class="ai4d-similar-block"><section class="ai4d-similar-section ai4d-similar-other">'
            . '<h3 class="ai4d-topics-header">Σχετικά άρθρα από άλλες διαβουλεύσεις <span class="ai4d-topics-ai-disclosure">AI-generated</span></h3>'
            . '<ul class="ai4d-similar-list">' . $this->li( $a, $c1 ) . '</ul></section></div>',
            $html
        );
        $s = AI4D_Topics_Renderer::similar_sections( get_post( $main ), AI4D_Topics_Settings::get_all() );
        $this->assertNull( $s['same'] );
    }

    public function test_empty_same_heading() {
        $this->settings( array( 'similar_same_show' => true, 'similar_same_header_text' => '' ) );
        list( $c1, $c3, $main, $a, $sib ) = $this->two_section_fixture();
        $this->store( $main, array( $this->item( $a, $c1 ) ), 0.5, $this->same( $c3, array( $sib ) ) );
        $html = $this->render_similar( $main );
        $this->assertStringStartsWith( '<section class="ai4d-similar-section ai4d-similar-same"><ul class="ai4d-similar-list">', $this->section( $html, 'same' ) );
        $this->assertStringContainsString( '<h3', $this->section( $html, 'other' ) );
    }

    public function test_same_escaping() {
        global $wpdb;
        $this->settings( array( 'similar_same_show' => true, 'similar_same_header_text' => 'H <script>alert(2)</script>' ) );
        list( $c1, $c3, $main, $a, $sib ) = $this->two_section_fixture();
        $wpdb->update( $wpdb->posts, array( 'post_title' => 'T <script>alert(1)</script>' ), array( 'ID' => $sib ) );
        clean_post_cache( $sib );
        $this->store( $main, array(), 0.5, $this->same( $c3, array( $sib ) ) );
        $html = $this->render_similar( $main );
        $this->assertStringContainsString( 'ai4d-similar-same', $html );
        $this->assertStringNotContainsString( '<script>', $html );
        $this->assertStringContainsString( '&lt;script&gt;', $html );
    }

    public function test_item_without_id_never_rendered_or_counted() {
        $this->settings( array( 'similar_same_show' => true, 'similar_same_count' => 1, 'similar_count' => 1 ) );
        list( $c1, $c3, $main, $a, $sib ) = $this->two_section_fixture();
        $same = $this->same( $c3, array( 0, $sib ) );
        $this->store( $main, array( array( 'id' => 0, 'score' => 0.9, 'group' => null ), array( 'score' => 0.9 ), $this->item( $a, $c1 ) ), 0.5, $same );
        $html = $this->render_similar( $main );
        $this->assertSame( array( 'Άρθρο ίδιας' ), $this->titles_in( $this->section( $html, 'same' ) ) );
        $this->assertSame( array( 'Άρθρο Α' ), $this->titles_in( $this->section( $html, 'other' ) ) );

        $s = AI4D_Topics_Renderer::similar_sections( get_post( $main ), AI4D_Topics_Settings::get_all(), true );
        $this->assertSame( 'hidden', $s['same']['rows'][0]['reason'] );
        $this->assertNull( $s['same']['rows'][0]['post'] );
        $this->assertSame( 'hidden', $s['other']['rows'][0]['reason'] );
        $this->assertSame( 'hidden', $s['other']['rows'][1]['reason'] );
    }

    public function test_sections_reasons_and_notes_for_metabox() {
        $this->settings( array(
            'similar_same_show'        => true,
            'similar_same_count'       => 1,
            'similar_count'            => 2,
            'similar_exclude_prefixes' => array( 'ΜΕΡΟΣ' ),
        ) );
        list( $c1, $c3, $main, $a, $sib ) = $this->two_section_fixture();
        $nb    = $this->grouped( $c3, 'NEIGHBOUR' );
        $sib2  = $this->grouped( $c3, 'SIB 2' );
        $part  = $this->grouped( $c1, 'ΜΕΡΟΣ Β' );
        $a2    = $this->grouped( $c1, 'Άρθρο Α2' );
        $u1    = $this->article( array( 'post_title' => 'U1' ) );
        $u2    = $this->article( array( 'post_title' => 'U2' ) );
        $draft = $this->article( array( 'post_status' => 'draft' ) );
        $this->store( $main, array(
            $this->item( $part, $c1 ), $this->item( $a, $c1 ), $this->item( $draft ),
            $this->item( $a2, $c1 ), $this->item( $u1 ), $this->item( $u2 ),
        ), 0.5, $this->same( $c3, array( $nb, $sib, $sib2 ), array( $nb ) ) );
        $settings = AI4D_Topics_Settings::get_all();

        $s = AI4D_Topics_Renderer::similar_sections( get_post( $main ), $settings, true );
        $reasons = function ( array $section ) {
            return array_map( function ( $r ) { return $r['reason']; }, $section['rows'] );
        };
        $this->assertSame( array( 'neighbour', null, 'over_count' ), $reasons( $s['same'] ) );
        $this->assertSame( array( 'prefix', null, 'hidden', 'per_consultation', null, 'over_count' ), $reasons( $s['other'] ) );
        $this->assertNull( $s['same']['note'] );
        $this->assertSame( 0.6, $s['same']['threshold'] );
        $this->assertSame( 0.5, $s['other']['threshold'] );

        // The page stops once each cap is filled.
        $page = AI4D_Topics_Renderer::similar_sections( get_post( $main ), $settings );
        $this->assertCount( 2, $page['same']['rows'] );
        $this->assertCount( 5, $page['other']['rows'] );

        // Notes.
        $off = AI4D_Topics_Renderer::similar_sections( get_post( $main ), array_merge( $settings, array( 'similar_same_show' => false ) ), true );
        $this->assertSame( 'switch_off', $off['same']['note'] );
        $this->assertFalse( $off['same']['shown'] );
        $this->assertNull( $off['other']['note'] );
        $this->assertFalse( $off['same']['rows'][1]['shown'] );

        update_post_meta( $main, '_ai4d_group', 'elsewhere' );
        $moved = AI4D_Topics_Renderer::similar_sections( get_post( $main ), $settings, true );
        $this->assertSame( 'group_changed', $moved['same']['note'] );
        update_post_meta( $main, '_ai4d_group', (string) $c3 );

        $stored = AI4D_Topics_Suggestions::get( $main );
        $stored['source_standard_clause'] = true;
        update_post_meta( $main, '_ai4d_similar', wp_json_encode( $stored ) );
        $std = AI4D_Topics_Renderer::similar_sections( get_post( $main ), $settings, true );
        $this->assertSame( 'standard_clause', $std['same']['note'] );
        $this->assertSame( 'standard_clause', $std['other']['note'] );
        $this->assertFalse( $std['other']['shown'] );

        $this->store( $main, array( $this->item( $a, $c1 ) ), null );
        $none = AI4D_Topics_Renderer::similar_sections( get_post( $main ), $settings, true );
        $this->assertSame( 'no_threshold', $none['other']['note'] );
        $this->assertNull( $none['same'] );

        delete_post_meta( $main, '_ai4d_similar' );
        $empty = AI4D_Topics_Renderer::similar_sections( get_post( $main ), $settings, true );
        $this->assertSame( array( 'two' => true, 'same' => null, 'other' => null ), $empty );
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
