<?php
/** A client whose get_similar() answers from a queue and records its params. */
class AI4D_Test_Similar_Client extends AI4D_Topics_API_Client {
    public $answers = array();
    public $calls   = array();

    public function get_similar( int $post_id, array $params = array() ): array {
        $this->calls[] = array( $post_id, $params );
        return array_shift( $this->answers );
    }

    public static function ok( array $items = array(), $profile = 'el-mpnet' ): array {
        return array(
            'data'        => array( 'profile' => $profile, 'threshold' => 0.8, 'source_standard_clause' => false, 'items' => $items ),
            'error'       => null,
            'error_class' => null,
            'not_found'   => false,
        );
    }

    public static function not_found(): array {
        return array( 'data' => null, 'error' => 'backend_404', 'error_class' => 'refused', 'not_found' => true );
    }

    public static function fail( string $code = 'gateway_OPERATION_NOT_FOUND' ): array {
        return array( 'data' => null, 'error' => $code, 'error_class' => 'unavailable', 'not_found' => false );
    }
}

class Test_Suggestions extends AI4D_Topics_Test_Case {

    private $client;
    private $suggestions;
    private $extractor;

    public function setUp(): void {
        parent::setUp();
        update_option( 'ai4d_topics_settings', array(
            'backend_url'      => 'https://api.example.com',
            'post_type'        => 'post',
            'include_tag'      => '',
            'exclude_tags'     => array(),
            'allowed_statuses' => array( 'publish' ),
            'allowed_authors'  => array(),
            'dry_run'          => false,
        ) );
        $this->client      = new AI4D_Test_Similar_Client();
        $this->extractor   = new AI4D_Topics_Extractor( $this->client );
        $this->suggestions = new AI4D_Topics_Suggestions( $this->client, $this->extractor );
    }

    public function tearDown(): void {
        delete_option( 'ai4d_topics_settings' );
        delete_option( 'ai4d_topics_similar_refresh_at' );
        delete_transient( 'ai4d_topics_toolkit_down' );
        unregister_post_type( 'ogd_hidden' );
        parent::tearDown();
    }

    private function post(): int {
        return self::factory()->post->create( array( 'post_status' => 'publish', 'post_content' => 'Some article text.' ) );
    }

    private function mark_sent( int $id ): string {
        $hash = AI4D_Topics_Extractor::payload_hash( $this->extractor->payload( get_post( $id ) ) );
        update_post_meta( $id, '_ai4d_sent_hash', $hash );
        return $hash;
    }

    private function stored( int $id ): ?array {
        $raw = get_post_meta( $id, '_ai4d_similar', true );
        return $raw === '' ? null : json_decode( $raw, true );
    }

    public function test_refresh_stores_shape() {
        $id = $this->post();
        $this->client->answers[] = AI4D_Test_Similar_Client::ok(
            array( array( 'id' => 7, 'score' => 0.91, 'group' => '12' ) ),
            'προφίλ-el'
        );
        $this->assertSame( 'stored', $this->suggestions->refresh( $id ) );
        $s = $this->stored( $id );
        $this->assertSame( array( 'fetched_at', 'profile', 'threshold', 'source_standard_clause', 'items' ), array_keys( $s ) );
        $this->assertSame( 'προφίλ-el', $s['profile'] );
        $this->assertSame( 0.8, $s['threshold'] );
        $this->assertFalse( $s['source_standard_clause'] );
        $this->assertSame( array( array( 'id' => 7, 'score' => 0.91, 'group' => '12' ) ), $s['items'] );
        $this->assertEqualsWithDelta( time(), $s['fetched_at'], 5 );
        $this->assertSame( $s, AI4D_Topics_Suggestions::get( $id ) );
        $this->assertSame( $s['fetched_at'], AI4D_Topics_Suggestions::fetched_at( $id ) );
    }

    public function test_refresh_passes_min_percentile_only_when_set() {
        $id = $this->post();
        $this->client->answers = array( AI4D_Test_Similar_Client::ok(), AI4D_Test_Similar_Client::ok() );
        $this->suggestions->refresh( $id );
        update_option( 'ai4d_topics_settings', array_merge( get_option( 'ai4d_topics_settings' ), array( 'similar_min_percentile' => '95' ) ) );
        $this->suggestions->refresh( $id );
        $this->assertSame( array( 'k' => 100, 'exclude_same_group' => true, 'max_per_group' => null ), $this->client->calls[0][1] );
        $this->assertSame( array( 'k' => 100, 'exclude_same_group' => true, 'max_per_group' => null, 'min_percentile' => '95' ), $this->client->calls[1][1] );
    }

    public function test_404_never_sent_stores_empty() {
        $id = $this->post();
        $this->client->answers[] = AI4D_Test_Similar_Client::not_found();
        $this->assertSame( 'empty', $this->suggestions->refresh( $id ) );
        $this->assertSame( array(), $this->stored( $id )['items'] );
        $this->assertSame( '', get_post_meta( $id, '_ai4d_resent_404_hash', true ) );
    }

    public function test_404_after_successful_send_triggers_one_resend() {
        $id   = $this->post();
        $hash = $this->mark_sent( $id );
        $this->assertFalse( $this->extractor->is_out_of_date( $id ) );
        $this->client->answers[] = AI4D_Test_Similar_Client::not_found();
        $this->assertSame( 'resend_404', $this->suggestions->refresh( $id ) );
        $this->assertSame( $hash, get_post_meta( $id, '_ai4d_resent_404_hash', true ) );
        $this->assertSame( '', get_post_meta( $id, '_ai4d_sent_hash', true ) );
        $this->assertTrue( $this->extractor->is_out_of_date( $id ) );
    }

    public function test_404_again_after_resend_is_listed_not_looped() {
        $id = $this->post();
        $this->mark_sent( $id );
        $this->client->answers = array( AI4D_Test_Similar_Client::not_found(), AI4D_Test_Similar_Client::not_found() );
        $this->assertSame( 'resend_404', $this->suggestions->refresh( $id ) );
        $this->mark_sent( $id ); // the re-send succeeded
        $this->assertSame( 'missing_after_resend', $this->suggestions->refresh( $id ) );
        $this->assertSame( array(), $this->stored( $id )['items'] );
        $this->assertFalse( $this->extractor->is_out_of_date( $id ) );
        $this->assertContains( $id, AI4D_Topics_Suggestions::missing_after_resend_ids() );
    }

    public function test_gateway_unknown_operation_is_failure_not_resend() {
        $id = $this->post();
        $this->mark_sent( $id );
        $this->client->answers[] = AI4D_Test_Similar_Client::fail( 'gateway_OPERATION_NOT_FOUND' );
        $this->assertSame( 'failed', $this->suggestions->refresh( $id ) );
        $this->assertSame( '', get_post_meta( $id, '_ai4d_resent_404_hash', true ) );
        $this->assertNotSame( '', get_post_meta( $id, '_ai4d_sent_hash', true ) );
        $this->assertSame( 1, json_decode( get_post_meta( $id, '_ai4d_similar_retry', true ), true )['attempts'] );
    }

    public function test_failure_keeps_last_good_and_sets_similar_retry() {
        $id = $this->post();
        $this->client->answers = array(
            AI4D_Test_Similar_Client::ok( array( array( 'id' => 3, 'score' => 0.9, 'group' => null ) ) ),
            AI4D_Test_Similar_Client::fail( 'backend_500' ),
            AI4D_Test_Similar_Client::fail( 'backend_500' ),
        );
        $this->suggestions->refresh( $id );
        $before = get_post_meta( $id, '_ai4d_similar', true );
        $this->assertSame( 'failed', $this->suggestions->refresh( $id ) );
        $this->assertSame( $before, get_post_meta( $id, '_ai4d_similar', true ) );
        $retry = json_decode( get_post_meta( $id, '_ai4d_similar_retry', true ), true );
        $this->assertSame( 1, $retry['attempts'] );
        $this->assertEqualsWithDelta( time() + 300, $retry['next_at'], 5 );
        $this->suggestions->refresh( $id );
        $retry = json_decode( get_post_meta( $id, '_ai4d_similar_retry', true ), true );
        $this->assertSame( 2, $retry['attempts'] );
        $this->assertEqualsWithDelta( time() + 1800, $retry['next_at'], 5 );
    }

    public function test_success_clears_similar_retry_and_toolkit_down() {
        $id = $this->post();
        update_post_meta( $id, '_ai4d_similar_retry', wp_slash( wp_json_encode( array( 'attempts' => 2, 'next_at' => time() + 99 ) ) ) );
        AI4D_Topics_Extractor::mark_toolkit_down();
        $this->client->answers[] = AI4D_Test_Similar_Client::ok();
        $this->suggestions->refresh( $id );
        $this->assertSame( '', get_post_meta( $id, '_ai4d_similar_retry', true ) );
        $this->assertFalse( AI4D_Topics_Extractor::toolkit_down() );
    }

    public function test_is_due_rules() {
        $id = $this->post();
        $this->assertTrue( AI4D_Topics_Suggestions::is_due( $id ) );

        $this->client->answers[] = AI4D_Test_Similar_Client::ok();
        $this->suggestions->refresh( $id );
        $this->assertFalse( AI4D_Topics_Suggestions::is_due( $id ) );

        update_option( 'ai4d_topics_similar_refresh_at', time() + 10 );
        $this->assertTrue( AI4D_Topics_Suggestions::is_due( $id ) );

        update_post_meta( $id, '_ai4d_similar_retry', wp_slash( wp_json_encode( array( 'attempts' => 1, 'next_at' => time() + 300 ) ) ) );
        $this->assertFalse( AI4D_Topics_Suggestions::is_due( $id ) );
        update_post_meta( $id, '_ai4d_similar_retry', wp_slash( wp_json_encode( array( 'attempts' => 1, 'next_at' => time() - 1 ) ) ) );
        $this->assertTrue( AI4D_Topics_Suggestions::is_due( $id ) );

        delete_option( 'ai4d_topics_similar_refresh_at' );
        AI4D_Topics_Suggestions::mark_all_for_refresh();
        $this->assertEqualsWithDelta( time(), (int) get_option( 'ai4d_topics_similar_refresh_at' ), 5 );
    }

    public function test_suggestion_failure_does_not_touch_extract_state() {
        $id = $this->post();
        update_post_meta( $id, '_ai4d_extraction_error', 'earlier_error' );
        $this->assertFalse( AI4D_Topics_Extractor::toolkit_down() );
        $this->client->answers[] = AI4D_Test_Similar_Client::fail( 'backend_500' );
        $this->suggestions->refresh( $id );
        $this->assertSame( 'earlier_error', get_post_meta( $id, '_ai4d_extraction_error', true ) );
        $this->assertFalse( AI4D_Topics_Extractor::toolkit_down() );
        $this->assertSame( '', get_post_meta( $id, '_ai4d_failed_hash', true ) );
    }

    public function test_missing_after_resend_includes_non_public_background_type() {
        register_post_type( 'ogd_hidden', array( 'public' => false, 'show_ui' => true ) );
        update_option( 'ai4d_topics_settings', array_merge( get_option( 'ai4d_topics_settings' ), array( 'background_post_types' => array( 'ogd_hidden' ) ) ) );
        $id = self::factory()->post->create( array( 'post_type' => 'ogd_hidden', 'post_status' => 'publish', 'post_content' => 'Body.' ) );
        $this->mark_sent( $id );
        $this->client->answers = array( AI4D_Test_Similar_Client::not_found(), AI4D_Test_Similar_Client::not_found() );
        $this->suggestions->refresh( $id );
        $this->mark_sent( $id );
        $this->assertSame( 'missing_after_resend', $this->suggestions->refresh( $id ) );
        $this->assertContains( $id, AI4D_Topics_Suggestions::missing_after_resend_ids() );
    }

    // --- 0.3.0: the same-consultation part ---

    private function settings( array $extra ): void {
        update_option( 'ai4d_topics_settings', array_merge( get_option( 'ai4d_topics_settings' ), $extra ) );
    }

    /** Switch on, and an article in group '12'. */
    private function grouped_post( string $group = '12' ): int {
        $this->settings( array( 'similar_same_show' => true ) );
        $id = $this->post();
        update_post_meta( $id, '_ai4d_group', $group );
        return $id;
    }

    private static function item( int $id, $group, float $score = 0.9 ): array {
        return array( 'id' => $id, 'score' => $score, 'group' => $group );
    }

    private function same_requests_ok( array $same_items = array() ): void {
        $this->client->answers = array(
            AI4D_Test_Similar_Client::ok( array( self::item( 3, '40' ) ) ),
            AI4D_Test_Similar_Client::ok( $same_items ),
        );
    }

    public function test_switch_off_single_request_no_same() {
        $id = $this->post();
        update_post_meta( $id, '_ai4d_group', '12' );
        $this->client->answers = array( AI4D_Test_Similar_Client::ok(), AI4D_Test_Similar_Client::ok() );
        $this->assertSame( 'stored', $this->suggestions->refresh( $id ) );
        $this->assertCount( 1, $this->client->calls );
        $this->assertSame( array( 'k' => 100, 'exclude_same_group' => true, 'max_per_group' => null ), $this->client->calls[0][1] );
        $this->assertArrayNotHasKey( 'same', $this->stored( $id ) );

        $this->settings( array( 'similar_min_percentile' => '95' ) );
        $this->suggestions->refresh( $id );
        $this->assertCount( 2, $this->client->calls );
        $this->assertSame( array( 'k' => 100, 'exclude_same_group' => true, 'max_per_group' => null, 'min_percentile' => '95' ), $this->client->calls[1][1] );
        $this->assertArrayNotHasKey( 'same', $this->stored( $id ) );
    }

    public function test_first_request_fails_no_second() {
        $id = $this->grouped_post();
        $this->client->answers = array( AI4D_Test_Similar_Client::fail( 'backend_500' ), AI4D_Test_Similar_Client::ok() );
        $this->assertSame( 'failed', $this->suggestions->refresh( $id ) );
        $this->assertCount( 1, $this->client->calls );
        $this->assertNull( $this->stored( $id ) );
        $this->assertSame( 'backend_500', $this->suggestions->last_error()['code'] );
    }

    public function test_not_found_with_switch_on_not_due_again() {
        $id = $this->grouped_post();
        $this->client->answers = array( AI4D_Test_Similar_Client::not_found(), AI4D_Test_Similar_Client::ok() );
        $this->assertSame( 'empty', $this->suggestions->refresh( $id ) );
        $this->assertCount( 1, $this->client->calls );
        $s = $this->stored( $id );
        $this->assertSame( array(), $s['items'] );
        $this->assertSame( array( 'fetched_at', 'group', 'threshold', 'items', 'neighbours' ), array_keys( $s['same'] ) );
        $this->assertSame( '12', $s['same']['group'] );
        $this->assertNull( $s['same']['threshold'] );
        $this->assertSame( array(), $s['same']['items'] );
        $this->assertSame( array(), $s['same']['neighbours'] );
        $this->assertFalse( AI4D_Topics_Suggestions::is_due( $id ) );
    }

    public function test_other_keeps_30() {
        $id    = $this->post();
        $items = array();
        for ( $i = 0; $i < 40; $i++ ) {
            $items[] = self::item( 100 + $i, (string) ( $i % 10 ) );
        }
        $this->client->answers[] = AI4D_Test_Similar_Client::ok( $items );
        $this->suggestions->refresh( $id );
        $this->assertSame( array_slice( $items, 0, 30 ), $this->stored( $id )['items'] );
    }

    public function test_other_caps_5_per_group() {
        $id    = $this->post();
        $items = array();
        for ( $i = 0; $i < 8; $i++ ) {
            $items[] = self::item( 100 + $i, '7' );
        }
        $items[] = self::item( 200, '8' );
        $items[] = self::item( 201, '8' );
        for ( $i = 0; $i < 3; $i++ ) {
            $items[] = self::item( 300 + $i, null );
        }
        $this->client->answers[] = AI4D_Test_Similar_Client::ok( $items );
        $this->suggestions->refresh( $id );
        $expected = array_merge( array_slice( $items, 0, 5 ), array_slice( $items, 8, 5 ) );
        $this->assertCount( 10, $expected );
        $this->assertSame( $expected, $this->stored( $id )['items'] );
    }

    public function test_switch_on_two_requests_and_same_stored() {
        $id = $this->grouped_post( '12' );
        $this->settings( array( 'similar_same_min_percentile' => '99', 'similar_min_percentile' => '99.9' ) );
        $this->same_requests_ok( array(
            self::item( 21, '12', 0.95 ),
            self::item( 22, '13' ),
            self::item( 23, null ),
            self::item( 24, 12, 0.85 ),
        ) );
        $this->client->answers[1]['data']['threshold'] = 0.7; // differs from request 1's 0.8
        $this->assertSame( 'stored', $this->suggestions->refresh( $id ) );
        $this->assertCount( 2, $this->client->calls );
        $this->assertSame( array( 'k' => 100, 'exclude_same_group' => true, 'max_per_group' => null, 'min_percentile' => '99.9' ), $this->client->calls[0][1] );
        $this->assertSame( array( 'k' => 100, 'exclude_same_group' => false, 'max_per_group' => null, 'min_percentile' => '99' ), $this->client->calls[1][1] );

        $s = $this->stored( $id );
        $this->assertSame( array( 'fetched_at', 'profile', 'threshold', 'source_standard_clause', 'items', 'same' ), array_keys( $s ) );
        $this->assertSame( array( self::item( 3, '40' ) ), $s['items'] );
        $this->assertSame( array( 'fetched_at', 'group', 'threshold', 'items', 'neighbours' ), array_keys( $s['same'] ) );
        $this->assertSame( '12', $s['same']['group'] );
        $this->assertSame( 0.7, $s['same']['threshold'] );
        $this->assertSame( 0.8, $s['threshold'] );
        $this->assertSame( array( self::item( 21, '12', 0.95 ), self::item( 24, '12', 0.85 ) ), $s['same']['items'] );
        $this->assertSame( array(), $s['same']['neighbours'] );
        $this->assertEqualsWithDelta( time(), $s['same']['fetched_at'], 5 );
        $this->assertNull( $this->suggestions->last_error() );
        $this->assertFalse( AI4D_Topics_Suggestions::is_due( $id ) );
    }

    public function test_same_keeps_20() {
        $id    = $this->grouped_post( '12' );
        $items = array();
        for ( $i = 0; $i < 25; $i++ ) {
            $items[] = self::item( 100 + $i, '12' );
        }
        $this->same_requests_ok( $items );
        $this->suggestions->refresh( $id );
        $this->assertSame( array_slice( $items, 0, 20 ), $this->stored( $id )['same']['items'] );
    }

    public function test_same_neighbours_stored() {
        $tag = (int) self::factory()->tag->create( array( 'name' => 'same-nb' ) );
        $loop = '<!-- wp:query ' . wp_json_encode( array( 'query' => array(
            'postType' => 'post', 'perPage' => 10, 'orderBy' => 'title', 'order' => 'asc', 'taxQuery' => array( 'post_tag' => array( $tag ) ),
        ) ) ) . ' --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->';
        $c = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Consultation', 'post_content' => $loop ) );
        wp_set_object_terms( $c, array( 'deliberation' ), 'post_tag' );
        $mk = function ( string $title ) use ( $tag ) {
            $p = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => $title, 'post_content' => 'Body.' ) );
            wp_set_object_terms( $p, array( $tag ), 'post_tag' );
            return $p;
        };
        $x = $mk( 'C' );
        $a = $mk( 'A' );
        $b = $mk( 'B' );
        $this->settings( array( 'similar_same_show' => true ) );
        update_post_meta( $b, '_ai4d_group', (string) $c );

        $this->same_requests_ok();
        $this->assertSame( 'stored', $this->suggestions->refresh( $b ) );
        $this->assertSame( array( $a, $x ), $this->stored( $b )['same']['neighbours'] );
    }

    public function test_switch_on_no_group_one_request() {
        $this->settings( array( 'similar_same_show' => true ) );
        $id = $this->post();
        $this->same_requests_ok();
        $this->assertSame( 'stored', $this->suggestions->refresh( $id ) );
        $this->assertCount( 1, $this->client->calls );
        $this->assertArrayNotHasKey( 'same', $this->stored( $id ) );
        $this->assertFalse( AI4D_Topics_Suggestions::is_due( $id ) );
    }

    public function test_source_standard_clause_skips_second_request() {
        $id     = $this->grouped_post();
        $answer = AI4D_Test_Similar_Client::ok();
        $answer['data']['source_standard_clause'] = true;
        $this->client->answers = array( $answer, AI4D_Test_Similar_Client::ok( array( self::item( 5, '12' ) ) ) );
        $this->assertSame( 'stored', $this->suggestions->refresh( $id ) );
        $this->assertCount( 1, $this->client->calls );
        $s = $this->stored( $id );
        $this->assertTrue( $s['source_standard_clause'] );
        $this->assertSame( '12', $s['same']['group'] );
        $this->assertSame( array(), $s['same']['items'] );
        $this->assertNull( $s['same']['threshold'] );
        $this->assertSame( array(), $s['same']['neighbours'] );
        $this->assertFalse( AI4D_Topics_Suggestions::is_due( $id ) );
    }

    public function test_second_request_fails_nothing_stored() {
        $id = $this->grouped_post();
        $this->same_requests_ok( array( self::item( 9, '12' ) ) );
        $this->suggestions->refresh( $id );
        $before = get_post_meta( $id, '_ai4d_similar', true );
        $this->assertArrayHasKey( 'same', json_decode( $before, true ) );

        $this->client->answers = array(
            AI4D_Test_Similar_Client::ok( array( self::item( 50, '41' ) ) ),
            AI4D_Test_Similar_Client::fail( 'backend_503' ),
        );
        $this->assertSame( 'failed', $this->suggestions->refresh( $id ) );
        $this->assertCount( 4, $this->client->calls );
        $this->assertSame( $before, get_post_meta( $id, '_ai4d_similar', true ) );
        $retry = json_decode( get_post_meta( $id, '_ai4d_similar_retry', true ), true );
        $this->assertSame( 'backend_503', $retry['code'] );
        $this->assertSame( 1, $retry['attempts'] );
        $this->assertSame( 'backend_503', $this->suggestions->last_error()['code'] );
    }

    public function test_second_request_404_discards_first() {
        $id = $this->grouped_post();
        $this->client->answers = array(
            AI4D_Test_Similar_Client::ok( array( self::item( 50, '41' ) ) ),
            AI4D_Test_Similar_Client::not_found(),
        );
        $this->assertSame( 'empty', $this->suggestions->refresh( $id ) );
        $this->assertCount( 2, $this->client->calls );
        $s = $this->stored( $id );
        $this->assertSame( array(), $s['items'] );
        $this->assertNull( $s['threshold'] );
        $this->assertNull( $s['profile'] );
        // The empty value carries the empty same, like any other stored empty value
        // with the switch on, so the article is not fetched again every pass.
        $this->assertSame( array(), $s['same']['items'] );
        $this->assertNull( $s['same']['threshold'] );
        $this->assertFalse( AI4D_Topics_Suggestions::is_due( $id ) );
    }

    public function test_click_keeps_stored_same() {
        $id   = $this->grouped_post();
        $same = array( 'fetched_at' => time() - 100, 'group' => '12', 'threshold' => 0.7, 'items' => array( self::item( 9, '12' ) ), 'neighbours' => array( 4 ) );
        update_post_meta( $id, '_ai4d_similar', wp_slash( wp_json_encode( array(
            'fetched_at' => time() - 100, 'profile' => 'el-mpnet', 'threshold' => 0.8, 'source_standard_clause' => false, 'items' => array(), 'same' => $same,
        ) ) ) );
        update_option( 'ai4d_topics_similar_refresh_at', time() - 50 );

        $this->same_requests_ok( array( self::item( 77, '12' ) ) );
        $this->assertSame( 'stored', $this->suggestions->refresh( $id, false ) );
        $this->assertCount( 1, $this->client->calls );
        $s = $this->stored( $id );
        $this->assertSame( $same, $s['same'] );
        $this->assertSame( array( self::item( 3, '40' ) ), $s['items'] );
        $this->assertEqualsWithDelta( time(), $s['fetched_at'], 5 );
        $this->assertTrue( AI4D_Topics_Suggestions::is_due( $id ) );
    }

    public function test_click_without_stored_same_stores_none() {
        $id = $this->grouped_post();
        $this->same_requests_ok( array( self::item( 77, '12' ) ) );
        $this->assertSame( 'stored', $this->suggestions->refresh( $id, false ) );
        $this->assertCount( 1, $this->client->calls );
        $this->assertArrayNotHasKey( 'same', $this->stored( $id ) );
        $this->assertTrue( AI4D_Topics_Suggestions::is_due( $id ) );
    }

    private function store_02x_value( int $id ): void {
        update_post_meta( $id, '_ai4d_similar', wp_slash( wp_json_encode( array(
            'fetched_at' => time(), 'profile' => 'el-mpnet', 'threshold' => 0.8, 'source_standard_clause' => false, 'items' => array(),
        ) ) ) );
        update_option( 'ai4d_topics_similar_refresh_at', time() - 50 );
    }

    public function test_is_due_when_same_missing() {
        $id = $this->grouped_post();
        $this->store_02x_value( $id );
        $this->assertTrue( AI4D_Topics_Suggestions::is_due( $id ) );

        $off = array_merge( AI4D_Topics_Settings::get_all(), array( 'similar_same_show' => false ) );
        $this->assertFalse( AI4D_Topics_Suggestions::is_due( $id, $off ) );
        $this->settings( array( 'similar_same_show' => false ) );
        $this->assertFalse( AI4D_Topics_Suggestions::is_due( $id ) );
        $on = array_merge( AI4D_Topics_Settings::get_all(), array( 'similar_same_show' => true ) );
        $this->assertTrue( AI4D_Topics_Suggestions::is_due( $id, $on ) );
    }

    public function test_is_due_respects_retry_with_same_missing() {
        $id = $this->grouped_post();
        $this->store_02x_value( $id );
        update_post_meta( $id, '_ai4d_similar_retry', wp_slash( wp_json_encode( array( 'attempts' => 1, 'next_at' => time() + 300 ) ) ) );
        $this->assertFalse( AI4D_Topics_Suggestions::is_due( $id ) );
    }

    public function test_is_due_when_same_older_than_marker() {
        $id = $this->grouped_post();
        update_post_meta( $id, '_ai4d_similar', wp_slash( wp_json_encode( array(
            'fetched_at' => time(), 'profile' => 'el-mpnet', 'threshold' => 0.8, 'source_standard_clause' => false, 'items' => array(),
            'same' => array( 'fetched_at' => time() - 100, 'group' => '12', 'threshold' => 0.7, 'items' => array(), 'neighbours' => array() ),
        ) ) ) );
        update_option( 'ai4d_topics_similar_refresh_at', time() - 50 );
        $this->assertTrue( AI4D_Topics_Suggestions::is_due( $id ) );
        update_option( 'ai4d_topics_similar_refresh_at', time() - 150 );
        $this->assertFalse( AI4D_Topics_Suggestions::is_due( $id ) );
    }
}
