<?php
class Test_Consultations extends AI4D_Topics_Test_Case {

    public function setUp(): void {
        parent::setUp();
        update_option( 'ai4d_topics_settings', array( 'post_type' => 'post', 'consultation_tag' => 'deliberation' ) );
    }

    public function tearDown(): void {
        delete_option( 'ai4d_topics_settings' );
        unregister_post_type( 'ogd_deliberation' );
        unregister_post_type( 'ogd_article' );
        parent::tearDown();
    }

    private function tag( string $name ): int {
        return (int) $this->factory->tag->create( array( 'name' => $name ) );
    }

    private function loop_markup( array $query ): string {
        return '<!-- wp:query ' . wp_json_encode( array( 'query' => $query ) ) . ' -->'
            . '<div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div>'
            . '<!-- /wp:query -->';
    }

    private function consultation( string $content, string $status = 'publish' ): int {
        $id = $this->factory->post->create( array(
            'post_type'    => 'post',
            'post_status'  => $status,
            'post_title'   => 'Consultation',
            'post_content' => $content,
        ) );
        wp_set_object_terms( $id, array( 'deliberation' ), 'post_tag' );
        return $id;
    }

    private function article( array $tag_ids = array(), array $extra = array() ): int {
        $id = $this->factory->post->create( array_merge( array( 'post_type' => 'post', 'post_status' => 'publish' ), $extra ) );
        if ( $tag_ids ) {
            wp_set_object_terms( $id, $tag_ids, 'post_tag' );
        }
        return $id;
    }

    private function flat_query( array $tag_ids, array $extra = array() ): array {
        return array_merge( array( 'postType' => 'post', 'perPage' => 10, 'taxQuery' => array( 'post_tag' => $tag_ids ) ), $extra );
    }

    public function test_parent_rule() {
        register_post_type( 'ogd_deliberation', array( 'public' => true, 'hierarchical' => true ) );
        register_post_type( 'ogd_article', array( 'public' => true, 'hierarchical' => true ) );
        $parent = $this->factory->post->create( array( 'post_type' => 'ogd_deliberation' ) );
        $child  = $this->factory->post->create( array( 'post_type' => 'ogd_article', 'post_parent' => $parent ) );
        $this->assertSame( (string) $parent, AI4D_Topics_Consultations::group_for( get_post( $child ) ) );

        // A parent that doesn't exist falls through to the Query Loop rule.
        $tag = $this->tag( 'topic-p' );
        $c   = $this->consultation( $this->loop_markup( $this->flat_query( array( $tag ) ) ) );
        $orphan = $this->article( array( $tag ) );
        global $wpdb;
        $wpdb->update( $wpdb->posts, array( 'post_parent' => 999999 ), array( 'ID' => $orphan ) );
        clean_post_cache( $orphan );
        AI4D_Topics_Consultations::reset();
        $this->assertSame( (string) $c, AI4D_Topics_Consultations::group_for( get_post( $orphan ) ) );
    }

    public function test_members_keep_query_loop_order() {
        $t1 = $this->tag( 'ord-title' );
        $c1 = $this->consultation( $this->loop_markup( $this->flat_query( array( $t1 ), array( 'orderBy' => 'title', 'order' => 'asc' ) ) ) );
        $pc = $this->article( array( $t1 ), array( 'post_title' => 'C' ) );
        $pa = $this->article( array( $t1 ), array( 'post_title' => 'A' ) );
        $pb = $this->article( array( $t1 ), array( 'post_title' => 'B' ) );

        $t2 = $this->tag( 'ord-date' );
        $c2 = $this->consultation( $this->loop_markup( $this->flat_query( array( $t2 ) ) ) );
        $d1 = $this->article( array( $t2 ), array( 'post_date' => '2024-01-01 10:00:00' ) );
        $d3 = $this->article( array( $t2 ), array( 'post_date' => '2024-03-01 10:00:00' ) );
        $d2 = $this->article( array( $t2 ), array( 'post_date' => '2024-02-01 10:00:00' ) );

        $m = AI4D_Topics_Consultations::members();
        $this->assertSame( array( $pa, $pb, $pc ), $m['consultations'][ $c1 ]['members'] );
        $this->assertSame( array( $d3, $d2, $d1 ), $m['consultations'][ $c2 ]['members'] );
    }

    private function ordered_loop(): array {
        $t = $this->tag( 'nb-tag' );
        $c = $this->consultation( $this->loop_markup( $this->flat_query( array( $t ), array( 'orderBy' => 'title', 'order' => 'asc' ) ) ) );
        $x = $this->article( array( $t ), array( 'post_title' => 'C' ) );
        $a = $this->article( array( $t ), array( 'post_title' => 'A' ) );
        $b = $this->article( array( $t ), array( 'post_title' => 'B' ) );
        return array( $c, $a, $b, $x );
    }

    public function test_neighbours_query_loop() {
        list( $c, $a, $b, $x ) = $this->ordered_loop();
        $g = (string) $c;
        $this->assertSame( array( $b ), AI4D_Topics_Consultations::neighbours( get_post( $a ), $g ) );
        $this->assertSame( array( $a, $x ), AI4D_Topics_Consultations::neighbours( get_post( $b ), $g ) );
        $this->assertSame( array( $b ), AI4D_Topics_Consultations::neighbours( get_post( $x ), $g ) );
        $outside = $this->article();
        $this->assertSame( array(), AI4D_Topics_Consultations::neighbours( get_post( $outside ), $g ) );
    }

    private function opengov_fixture(): array {
        register_post_type( 'ogd_deliberation', array( 'public' => true, 'hierarchical' => true ) );
        register_post_type( 'ogd_article', array( 'public' => true, 'hierarchical' => true ) );
        $parent = $this->factory->post->create( array( 'post_type' => 'ogd_deliberation' ) );
        $mk     = function ( int $order, array $extra = array() ) use ( $parent ) {
            return $this->factory->post->create( array_merge( array( 'post_type' => 'ogd_article', 'post_parent' => $parent, 'menu_order' => $order ), $extra ) );
        };
        return array( $parent, $mk );
    }

    public function test_neighbours_opengov_order() {
        list( $parent, $mk ) = $this->opengov_fixture();
        $o2  = $mk( 2 );
        $o1a = $mk( 1 );
        $o1b = $mk( 1 );
        $o3  = $mk( 3 );
        $mk( 1, array( 'post_status' => 'draft' ) );
        $this->factory->post->create( array( 'post_type' => 'ogd_deliberation', 'post_parent' => $parent, 'menu_order' => 1 ) );
        $g = (string) $parent;

        // Order: o1a, o1b, o2, o3.
        $this->assertSame( array( $o1b ), AI4D_Topics_Consultations::neighbours( get_post( $o1a ), $g ) );
        $this->assertSame( array( $o1a, $o2 ), AI4D_Topics_Consultations::neighbours( get_post( $o1b ), $g ) );
        $this->assertSame( array( $o1b, $o3 ), AI4D_Topics_Consultations::neighbours( get_post( $o2 ), $g ) );
        $this->assertSame( array( $o2 ), AI4D_Topics_Consultations::neighbours( get_post( $o3 ), $g ) );
    }

    public function test_neighbours_opengov_memoised() {
        list( $parent, $mk ) = $this->opengov_fixture();
        $a     = $mk( 1 );
        $b     = $mk( 2 );
        $count = 0;
        $cb    = function ( $q ) use ( &$count, $parent ) {
            if ( (int) $q->get( 'post_parent' ) === $parent ) {
                $count++;
            }
        };
        add_action( 'pre_get_posts', $cb );
        $g = (string) $parent;
        AI4D_Topics_Consultations::neighbours( get_post( $a ), $g );
        AI4D_Topics_Consultations::neighbours( get_post( $b ), $g );
        $this->assertSame( 1, $count );
        AI4D_Topics_Consultations::reset();
        AI4D_Topics_Consultations::neighbours( get_post( $a ), $g );
        $this->assertSame( 2, $count );
        remove_action( 'pre_get_posts', $cb );
    }

    public function test_neighbours_two_post_types_same_parent() {
        list( $parent, $mk ) = $this->opengov_fixture();
        register_post_type( 'ogd_other', array( 'public' => true, 'hierarchical' => true ) );
        $mk2 = function ( int $order ) use ( $parent ) {
            return $this->factory->post->create( array( 'post_type' => 'ogd_other', 'post_parent' => $parent, 'menu_order' => $order ) );
        };
        $a1 = $mk( 1 );
        $a2 = $mk( 2 );
        $b1 = $mk2( 1 );
        $b2 = $mk2( 2 );
        $g  = (string) $parent;
        $this->assertSame( array( $b2 ), AI4D_Topics_Consultations::neighbours( get_post( $b1 ), $g ) );
        $this->assertSame( array( $a2 ), AI4D_Topics_Consultations::neighbours( get_post( $a1 ), $g ) );
        $this->assertSame( array( $b1 ), AI4D_Topics_Consultations::neighbours( get_post( $b2 ), $g ) );
        $this->assertSame( array( $a1 ), AI4D_Topics_Consultations::neighbours( get_post( $a2 ), $g ) );
        unregister_post_type( 'ogd_other' );
    }

    public function test_neighbours_wrong_group() {
        list( $parent, $mk ) = $this->opengov_fixture();
        $a = $mk( 1 );
        $mk( 2 );
        $this->assertSame( array(), AI4D_Topics_Consultations::neighbours( get_post( $a ), '999999' ) );
    }

    public function test_query_loop_flat_tag_filter() {
        $tag = $this->tag( 'topic-a' );
        $c   = $this->consultation( $this->loop_markup( $this->flat_query( array( $tag ) ) ) );
        $a   = $this->article( array( $tag ) );
        $b   = $this->article();

        $this->assertSame( (string) $c, AI4D_Topics_Consultations::group_for( get_post( $a ) ) );
        $this->assertNull( AI4D_Topics_Consultations::group_for( get_post( $b ) ) );
        $m = AI4D_Topics_Consultations::members();
        $this->assertSame( array( $a ), $m['consultations'][ $c ]['members'] );
        $this->assertSame( 'query_loop', $m['consultations'][ $c ]['kind'] );
        $this->assertNull( $m['consultations'][ $c ]['warning'] );
    }

    public function test_query_loop_multiple_tags() {
        $t1 = $this->tag( 'topic-74' );
        $t2 = $this->tag( 'topic-75' );
        $c  = $this->consultation( $this->loop_markup( $this->flat_query( array( $t1, $t2 ) ) ) );
        $a  = $this->article( array( $t1 ) );
        $b  = $this->article( array( $t2 ) );
        $this->assertSame( (string) $c, AI4D_Topics_Consultations::group_for( get_post( $a ) ) );
        $this->assertSame( (string) $c, AI4D_Topics_Consultations::group_for( get_post( $b ) ) );
    }

    public function test_query_loop_nested_in_group_and_columns() {
        $tag    = $this->tag( 'topic-nested' );
        $inner  = $this->loop_markup( $this->flat_query( array( $tag ) ) );
        $markup = '<!-- wp:group --><div class="wp-block-group"><!-- wp:columns --><div class="wp-block-columns">'
            . '<!-- wp:column --><div class="wp-block-column">' . $inner . '</div><!-- /wp:column -->'
            . '</div><!-- /wp:columns --></div><!-- /wp:group -->';
        $c = $this->consultation( $markup );
        $a = $this->article( array( $tag ) );
        $this->assertSame( (string) $c, AI4D_Topics_Consultations::group_for( get_post( $a ) ) );
    }

    public function test_inherit_true_ignored() {
        $tag = $this->tag( 'topic-inherit' );
        $c   = $this->consultation( $this->loop_markup( $this->flat_query( array( $tag ), array( 'inherit' => true ) ) ) );
        $a   = $this->article( array( $tag ) );
        $m   = AI4D_Topics_Consultations::members();
        $this->assertSame( 'no_query_loop', $m['consultations'][ $c ]['warning'] );
        $this->assertSame( array(), $m['consultations'][ $c ]['members'] );
        $this->assertNull( AI4D_Topics_Consultations::group_for( get_post( $a ) ) );
    }

    public function test_no_query_loop_warning() {
        $c = $this->consultation( '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->' );
        $m = AI4D_Topics_Consultations::members();
        $this->assertSame( 'no_query_loop', $m['consultations'][ $c ]['warning'] );
        $this->assertSame( array(), $m['consultations'][ $c ]['members'] );
    }

    public function test_unfiltered_query_loop_is_unusable_not_ambiguous() {
        $tag = $this->tag( 'topic-ok' );
        $ok  = $this->consultation( $this->loop_markup( $this->flat_query( array( $tag ) ) ) );
        $bad = $this->consultation( $this->loop_markup( array( 'postType' => 'post', 'perPage' => 5 ) ) );
        $a   = $this->article( array( $tag ) );
        $this->article();

        $m = AI4D_Topics_Consultations::members();
        $this->assertSame( 'unfiltered_query_loop', $m['consultations'][ $bad ]['warning'] );
        $this->assertSame( array(), $m['consultations'][ $bad ]['members'] );
        $this->assertSame( (string) $ok, AI4D_Topics_Consultations::group_for( get_post( $a ) ) );
        $this->assertSame( array(), AI4D_Topics_Consultations::ambiguous_ids() );
    }

    public function test_exclusion_only_query_loop_is_unfiltered() {
        $deliberation = get_term_by( 'slug', 'deliberation', 'post_tag' );
        $tag_id       = $deliberation ? (int) $deliberation->term_id : $this->tag( 'deliberation' );
        $c = $this->consultation( $this->loop_markup( array(
            'postType' => 'post',
            'perPage'  => 5,
            'taxQuery' => array( 'exclude' => array( 'post_tag' => array( $tag_id ) ) ),
        ) ) );
        $this->article();
        $m = AI4D_Topics_Consultations::members();
        $this->assertSame( 'unfiltered_query_loop', $m['consultations'][ $c ]['warning'] );
        $this->assertSame( array(), $m['consultations'][ $c ]['members'] );
    }

    public function test_article_in_two_consultations_gets_no_group_and_is_listed() {
        $tag = $this->tag( 'topic-shared' );
        $this->consultation( $this->loop_markup( $this->flat_query( array( $tag ) ) ) );
        $this->consultation( $this->loop_markup( $this->flat_query( array( $tag ) ) ) );
        $a = $this->article( array( $tag ) );
        $this->assertNull( AI4D_Topics_Consultations::group_for( get_post( $a ) ) );
        $this->assertSame( array( $a ), AI4D_Topics_Consultations::ambiguous_ids() );
    }

    public function test_unpublished_consultation_ignored() {
        $tag = $this->tag( 'topic-draft' );
        $c   = $this->consultation( $this->loop_markup( $this->flat_query( array( $tag ) ) ), 'draft' );
        $a   = $this->article( array( $tag ) );
        $m   = AI4D_Topics_Consultations::members();
        $this->assertArrayNotHasKey( $c, $m['consultations'] );
        $this->assertNull( AI4D_Topics_Consultations::group_for( get_post( $a ) ) );
    }

    public function test_consultation_not_its_own_member() {
        $deliberation = $this->tag( 'deliberation-x' );
        $c = $this->consultation( '' );
        wp_set_object_terms( $c, array( $deliberation ), 'post_tag', true );
        wp_update_post( array( 'ID' => $c, 'post_content' => $this->loop_markup( $this->flat_query( array( $deliberation ) ) ) ) );
        $a = $this->article( array( $deliberation ) );
        $m = AI4D_Topics_Consultations::members();
        $this->assertNotContains( $c, $m['consultations'][ $c ]['members'] );
        $this->assertContains( $a, $m['consultations'][ $c ]['members'] );
    }

    public function test_members_include_unpaged_results() {
        $tag = $this->tag( 'topic-many' );
        $c   = $this->consultation( $this->loop_markup( $this->flat_query( array( $tag ), array( 'perPage' => 2, 'offset' => 1 ) ) ) );
        $ids = array();
        for ( $i = 0; $i < 5; $i++ ) {
            $ids[] = $this->article( array( $tag ) );
        }
        $m = AI4D_Topics_Consultations::members();
        $got = $m['consultations'][ $c ]['members'];
        sort( $got );
        sort( $ids );
        $this->assertSame( $ids, $got );
    }

    public function test_group_is_decimal_string() {
        $tag = $this->tag( 'topic-str' );
        $this->consultation( $this->loop_markup( $this->flat_query( array( $tag ) ) ) );
        $a = $this->article( array( $tag ) );
        $g = AI4D_Topics_Consultations::group_for( get_post( $a ) );
        $this->assertIsString( $g );
        $this->assertMatchesRegularExpression( '/^[1-9][0-9]*$/', $g );
    }

    public function test_memo_reset() {
        $tag = $this->tag( 'topic-memo' );
        $c   = $this->consultation( $this->loop_markup( $this->flat_query( array( $tag ) ) ) );
        $a   = $this->article();
        $this->assertNull( AI4D_Topics_Consultations::group_for( get_post( $a ) ) );
        wp_set_object_terms( $a, array( $tag ), 'post_tag' );
        $this->assertNull( AI4D_Topics_Consultations::group_for( get_post( $a ) ) ); // memoised
        AI4D_Topics_Consultations::reset();
        $this->assertSame( (string) $c, AI4D_Topics_Consultations::group_for( get_post( $a ) ) );
    }

    private function pattern( string $content, array $extra = array() ): int {
        return (int) $this->factory->post->create( array_merge( array(
            'post_type'    => 'wp_block',
            'post_status'  => 'publish',
            'post_title'   => 'Pattern',
            'post_content' => $content,
        ), $extra ) );
    }

    private function ref( int $id ): string {
        return '<!-- wp:block {"ref":' . $id . '} /-->';
    }

    private function consultation_info( int $c ): array {
        AI4D_Topics_Consultations::reset();
        $m = AI4D_Topics_Consultations::members();
        return $m['consultations'][ $c ];
    }

    public function test_loop_inside_synced_pattern() {
        $tag = $this->tag( 'topic-sp' );
        $a   = $this->article( array( $tag ) );
        $this->article();
        $p = $this->pattern( $this->loop_markup( $this->flat_query( array( $tag ) ) ) );
        $c = $this->consultation( $this->ref( $p ) );

        $info = $this->consultation_info( $c );
        $this->assertSame( array( $a ), $info['members'] );
        $this->assertNull( $info['warning'] );
    }

    public function test_pattern_inside_group_and_nested_pattern() {
        $tag = $this->tag( 'topic-nest' );
        $a   = $this->article( array( $tag ) );
        $p   = $this->pattern( $this->loop_markup( $this->flat_query( array( $tag ) ) ) );

        $c1 = $this->consultation( '<!-- wp:group --><div class="wp-block-group">' . $this->ref( $p ) . '</div><!-- /wp:group -->' );
        $info = $this->consultation_info( $c1 );
        $this->assertSame( array( $a ), $info['members'] );
        $this->assertNull( $info['warning'] );

        $outer = $this->pattern( '<!-- wp:group --><div class="wp-block-group">' . $this->ref( $p ) . '</div><!-- /wp:group -->' );
        $c2    = $this->consultation( $this->ref( $outer ) );
        $info  = $this->consultation_info( $c2 );
        $this->assertSame( array( $a ), $info['members'] );
        $this->assertNull( $info['warning'] );
    }

    public function test_pattern_cycles_terminate() {
        $self = $this->pattern( 'x' );
        wp_update_post( array( 'ID' => $self, 'post_content' => $this->ref( $self ) ) );
        $c = $this->consultation( $this->ref( $self ) );
        $this->assertSame( 'no_query_loop', $this->consultation_info( $c )['warning'] );

        $p1 = $this->pattern( 'x' );
        $p2 = $this->pattern( $this->ref( $p1 ) );
        wp_update_post( array( 'ID' => $p1, 'post_content' => $this->ref( $p2 ) ) );
        $c2 = $this->consultation( $this->ref( $p1 ) );
        $this->assertSame( 'no_query_loop', $this->consultation_info( $c2 )['warning'] );

        $tag = $this->tag( 'topic-cyc' );
        $a   = $this->article( array( $tag ) );
        $q1  = $this->pattern( 'x' );
        $q2  = $this->pattern( $this->ref( $q1 ) . $this->loop_markup( $this->flat_query( array( $tag ) ) ) );
        wp_update_post( array( 'ID' => $q1, 'post_content' => $this->ref( $q2 ) ) );
        $c3   = $this->consultation( $this->ref( $q1 ) );
        $info = $this->consultation_info( $c3 );
        $this->assertSame( array( $a ), $info['members'] );
        $this->assertNull( $info['warning'] );
    }

    public function test_deep_nesting_is_capped() {
        $tag = $this->tag( 'topic-deep' );
        $this->article( array( $tag ) );
        $id = $this->pattern( $this->loop_markup( $this->flat_query( array( $tag ) ) ) );
        for ( $i = 0; $i < 15; $i++ ) {
            $id = $this->pattern( $this->ref( $id ) );
        }
        $c = $this->consultation( $this->ref( $id ) );
        $this->assertSame( 'no_query_loop', $this->consultation_info( $c )['warning'] );
    }

    public function test_unusable_pattern_refs_are_ignored() {
        $tag    = $this->tag( 'topic-bad' );
        $markup = $this->loop_markup( $this->flat_query( array( $tag ) ) );
        $this->article( array( $tag ) );
        $page  = $this->factory->post->create( array( 'post_type' => 'page', 'post_content' => $markup ) );
        $draft = $this->pattern( $markup, array( 'post_status' => 'draft' ) );
        $pw    = $this->pattern( $markup, array( 'post_password' => 'secret' ) );
        foreach ( array( 999999, $page, $draft, $pw ) as $ref ) {
            $c = $this->consultation( $this->ref( $ref ) );
            $this->assertSame( 'no_query_loop', $this->consultation_info( $c )['warning'], 'ref ' . $ref );
        }

        // ref 0 must not fall back to the global $post (core skips empty refs).
        $open = $this->pattern( $markup );
        $GLOBALS['post'] = get_post( $open );
        $c = $this->consultation( $this->ref( 0 ) );
        $this->assertSame( 'no_query_loop', $this->consultation_info( $c )['warning'], 'ref 0' );
        unset( $GLOBALS['post'] );
    }

    public function test_unfiltered_loop_in_pattern() {
        $p = $this->pattern( $this->loop_markup( array( 'postType' => 'post', 'perPage' => 10 ) ) );
        $c = $this->consultation( $this->ref( $p ) );
        $this->assertSame( 'unfiltered_query_loop', $this->consultation_info( $c )['warning'] );
    }

    // ---- child pages of the consultation parent page (0.3.1) -------------------------

    /** Merge keys into the stored settings and drop the memo. */
    private function set( array $extra ): void {
        update_option( 'ai4d_topics_settings', array_merge( (array) get_option( 'ai4d_topics_settings', array() ), $extra ) );
        AI4D_Topics_Consultations::reset();
    }

    /** The published page whose direct children are consultations. */
    private function parent_page(): int {
        return (int) $this->factory->post->create( array(
            'post_type'   => 'page',
            'post_status' => 'publish',
            'post_title'  => 'Deliberations',
        ) );
    }

    private function child_page( int $parent, string $content, string $status = 'publish' ): int {
        return (int) $this->factory->post->create( array(
            'post_type'    => 'page',
            'post_status'  => $status,
            'post_parent'  => $parent,
            'post_title'   => 'Consultation page',
            'post_content' => $content,
        ) );
    }

    /** The consultations, recomputed. */
    private function consultations(): array {
        AI4D_Topics_Consultations::reset();
        return AI4D_Topics_Consultations::members()['consultations'];
    }

    /** A pre_get_posts counter for the child-page query of $parent. */
    private function child_query_counter( int $parent, int &$count ): callable {
        $cb = function ( $q ) use ( $parent, &$count ) {
            if ( $q->get( 'post_type' ) === 'page' && (int) $q->get( 'post_parent' ) === $parent ) {
                $count++;
            }
        };
        add_action( 'pre_get_posts', $cb );
        return $cb;
    }

    public function test_child_page_is_consultation() {
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $t     = $this->tag( 'page-ord' );
        $child = $this->child_page( $parent, $this->loop_markup( $this->flat_query( array( $t ), array( 'orderBy' => 'title', 'order' => 'asc' ) ) ) );
        $pc    = $this->article( array( $t ), array( 'post_title' => 'C' ) );
        $pa    = $this->article( array( $t ), array( 'post_title' => 'A' ) );
        $pb    = $this->article( array( $t ), array( 'post_title' => 'B' ) );

        $c = $this->consultations();
        $this->assertArrayHasKey( $child, $c );
        $this->assertSame( 'page_query_loop', $c[ $child ]['kind'] );
        $this->assertSame( array( $pa, $pb, $pc ), $c[ $child ]['members'] );
        $this->assertNull( $c[ $child ]['warning'] );
        $this->assertSame( 'Consultation page', $c[ $child ]['title'] );
    }

    public function test_child_pages_ignored_when() {
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $t      = $this->tag( 'page-ign' );
        $markup = $this->loop_markup( $this->flat_query( array( $t ) ) );
        $this->article( array( $t ) );

        $live       = $this->child_page( $parent, $markup );
        $draft      = $this->child_page( $parent, $markup, 'draft' );
        $grandchild = $this->child_page( $live, $markup );
        $top        = $this->child_page( 0, $markup );
        $restored   = $this->child_page( $parent, $markup );
        wp_trash_post( $restored );
        wp_untrash_post( $restored );
        $this->assertSame( 'draft', get_post_status( $restored ) );

        $c = $this->consultations();
        $this->assertArrayHasKey( $live, $c, 'the published child counts' );
        $this->assertArrayNotHasKey( $draft, $c, 'draft child' );
        $this->assertArrayNotHasKey( $grandchild, $c, 'grandchild' );
        $this->assertArrayNotHasKey( $top, $c, 'top-level page' );
        $this->assertArrayNotHasKey( $parent, $c, 'the parent itself' );
        $this->assertArrayNotHasKey( $restored, $c, 'restored from trash (draft)' );

        $this->set( array( 'consultation_parent_page' => 0 ) );
        $this->assertArrayNotHasKey( $live, $this->consultations(), 'parent setting 0' );
    }

    public function test_child_page_warnings() {
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $this->article();
        $none       = $this->child_page( $parent, '<!-- wp:paragraph --><p>Latest</p><!-- /wp:paragraph -->' );
        $unfiltered = $this->child_page( $parent, $this->loop_markup( array( 'postType' => 'post', 'perPage' => 5 ) ) );

        $c = $this->consultations();
        $this->assertSame( 'page_query_loop', $c[ $none ]['kind'] );
        $this->assertSame( 'no_query_loop', $c[ $none ]['warning'] );
        $this->assertSame( array(), $c[ $none ]['members'] );
        $this->assertSame( 'page_query_loop', $c[ $unfiltered ]['kind'] );
        $this->assertSame( 'unfiltered_query_loop', $c[ $unfiltered ]['warning'] );
        $this->assertSame( array(), $c[ $unfiltered ]['members'] );
        $this->assertSame( array(), AI4D_Topics_Consultations::members()['owner'] );
    }

    public function test_child_page_body_is_synced_pattern() {
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $t     = $this->tag( 'page-sp' );
        $a     = $this->article( array( $t ) );
        $this->article();
        $p     = $this->pattern( $this->loop_markup( $this->flat_query( array( $t ) ) ) );
        $child = $this->child_page( $parent, $this->ref( $p ) );

        $c = $this->consultations();
        $this->assertSame( array( $a ), $c[ $child ]['members'] );
        $this->assertNull( $c[ $child ]['warning'] );
    }

    public function test_page_part_skipped_when_pages_processed() {
        $parent = $this->parent_page();
        $t      = $this->tag( 'page-proc' );
        $child  = $this->child_page( $parent, $this->loop_markup( $this->flat_query( array( $t ) ) ) );
        $this->article( array( $t ) );
        $count  = 0;
        $cb     = $this->child_query_counter( $parent, $count );

        $this->set( array( 'consultation_parent_page' => $parent, 'post_type' => 'page' ) );
        $c = $this->consultations();
        $this->assertArrayNotHasKey( $child, $c, 'page inline' );
        $this->assertSame( array(), array_filter( $c, function ( $e ) {
            return $e['kind'] === 'page_query_loop';
        } ) );
        $this->assertSame( 0, $count, 'page inline: no child query' );

        $this->set( array( 'post_type' => 'post', 'background_post_types' => array( 'page' ) ) );
        $c = $this->consultations();
        $this->assertArrayNotHasKey( $child, $c, 'page in background' );
        $this->assertSame( 0, $count, 'page in background: no child query' );

        remove_action( 'pre_get_posts', $cb );
    }

    public function test_page_part_runs_for_other_hierarchical_inline_type() {
        register_post_type( 'ogd_article', array( 'public' => true, 'hierarchical' => true ) );
        register_taxonomy_for_object_type( 'post_tag', 'ogd_article' );
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent, 'post_type' => 'ogd_article' ) );
        $t  = $this->tag( 'page-ogd' );
        $mk = function ( array $tags ) {
            $id = (int) $this->factory->post->create( array( 'post_type' => 'ogd_article', 'post_status' => 'publish' ) );
            if ( $tags ) {
                wp_set_object_terms( $id, $tags, 'post_tag' );
            }
            return $id;
        };
        $a1 = $mk( array( $t ) );
        $a2 = $mk( array( $t ) );
        $mk( array() );
        $this->article( array( $t ) ); // a post, not an ogd_article
        $child = $this->child_page( $parent, $this->loop_markup( array( 'postType' => 'ogd_article', 'perPage' => 10, 'taxQuery' => array( 'post_tag' => array( $t ) ) ) ) );

        $c = $this->consultations();
        $this->assertArrayHasKey( $child, $c );
        $this->assertSame( 'page_query_loop', $c[ $child ]['kind'] );
        $members = $c[ $child ]['members'];
        sort( $members );
        $this->assertSame( array( $a1, $a2 ), $members );
        $this->assertSame( (string) $child, AI4D_Topics_Consultations::group_for( get_post( $a1 ) ) );
    }

    public function test_both_rules_together() {
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $tx = $this->tag( 'both-x' );
        $ty = $this->tag( 'both-y' );
        $t  = $this->consultation( $this->loop_markup( $this->flat_query( array( $tx ) ) ) );
        $p  = $this->child_page( $parent, $this->loop_markup( $this->flat_query( array( $ty ) ) ) );
        $x  = $this->article( array( $tx ) );
        $y  = $this->article( array( $ty ) );
        $z  = $this->article( array( $tx, $ty ) );

        $c = $this->consultations();
        $this->assertSame( 'query_loop', $c[ $t ]['kind'] );
        $this->assertSame( 'page_query_loop', $c[ $p ]['kind'] );
        $this->assertSame( (string) $t, AI4D_Topics_Consultations::group_for( get_post( $x ) ) );
        $this->assertSame( (string) $p, AI4D_Topics_Consultations::group_for( get_post( $y ) ) );
        $this->assertSame( array( $z ), AI4D_Topics_Consultations::ambiguous_ids() );
        $this->assertNull( AI4D_Topics_Consultations::group_for( get_post( $z ) ) );
        $this->assertSame( array( $t, $p ), AI4D_Topics_Consultations::members()['owner'][ $z ] );
    }

    public function test_page_part_failure_keeps_tagged_part() {
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $tx = $this->tag( 'fail-x' );
        $ty = $this->tag( 'fail-y' );
        $t  = $this->consultation( $this->loop_markup( $this->flat_query( array( $tx ) ) ) );
        $p  = $this->child_page( $parent, $this->loop_markup( $this->flat_query( array( $ty ) ) ) );
        $x  = $this->article( array( $tx ) );
        $y  = $this->article( array( $ty ) );

        $boom = function ( $q ) use ( $parent ) {
            if ( $q->get( 'post_type' ) === 'page' && (int) $q->get( 'post_parent' ) === $parent ) {
                throw new RuntimeException( 'boom' );
            }
        };
        add_action( 'pre_get_posts', $boom );
        $tmp = tempnam( sys_get_temp_dir(), 'ai4d-log' );
        $old = ini_get( 'error_log' );
        ini_set( 'error_log', $tmp );
        try {
            AI4D_Topics_Consultations::reset();
            $m = AI4D_Topics_Consultations::members();
        } finally {
            ini_set( 'error_log', (string) $old );
            remove_action( 'pre_get_posts', $boom );
        }
        $log = (string) file_get_contents( $tmp );
        unlink( $tmp );

        $this->assertSame( array( $t ), array_keys( $m['consultations'] ) );
        $this->assertArrayNotHasKey( $p, $m['consultations'] );
        $this->assertSame( array( $t ), $m['owner'][ $x ] );
        $this->assertArrayNotHasKey( $y, $m['owner'] );
        $this->assertStringContainsString( 'ai4d-topics: consultation page lookup failed: boom', $log );
    }

    public function test_page_group_and_neighbours() {
        $parent = $this->parent_page();
        $this->set( array( 'consultation_parent_page' => $parent ) );
        $t = $this->tag( 'page-nb' );
        $p = $this->child_page( $parent, $this->loop_markup( $this->flat_query( array( $t ), array( 'orderBy' => 'title', 'order' => 'asc' ) ) ) );
        $c = $this->article( array( $t ), array( 'post_title' => 'C' ) );
        $a = $this->article( array( $t ), array( 'post_title' => 'A' ) );
        $b = $this->article( array( $t ), array( 'post_title' => 'B' ) );
        AI4D_Topics_Consultations::reset();

        $this->assertSame( (string) $p, AI4D_Topics_Consultations::group_for( get_post( $b ) ) );
        $this->assertSame( array( $a, $c ), AI4D_Topics_Consultations::neighbours( get_post( $b ), (string) $p ) );
    }
}
