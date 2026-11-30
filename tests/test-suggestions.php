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
        $this->assertSame( array(), $this->client->calls[0][1] );
        $this->assertSame( array( 'min_percentile' => '95' ), $this->client->calls[1][1] );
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
}
