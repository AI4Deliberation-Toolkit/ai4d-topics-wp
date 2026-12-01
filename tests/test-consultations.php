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
}
