<?php
/**
 * Similar-article suggestions: fetch from the toolkit and store in post meta.
 *
 * A failure here has its own retry (_ai4d_similar_retry) and never touches the
 * extract state or the toolkit-down mark (decision 7).
 */

defined( 'ABSPATH' ) || exit;

class AI4D_Topics_Suggestions {

    const RETRY_DELAYS  = array( 300, 1800, 7200, 86400 );
    const REFRESH_OPTION = 'ai4d_topics_similar_refresh_at';

    const STORED               = 'stored';
    const EMPTY_RESULT         = 'empty';
    const RESEND_404           = 'resend_404';
    const MISSING_AFTER_RESEND = 'missing_after_resend';
    const FAILED               = 'failed';

    private $client;
    private $extractor;
    private $last_error = null;

    public function __construct( ?AI4D_Topics_API_Client $client = null, ?AI4D_Topics_Extractor $extractor = null ) {
        $this->client    = $client ?: new AI4D_Topics_API_Client();
        $this->extractor = $extractor ?: new AI4D_Topics_Extractor( $this->client );
    }

    /** Fetch and store one article's suggestions. Returns one of the class constants' values. */
    public function refresh( int $post_id ): string {
        $this->last_error = null;
        $settings = AI4D_Topics_Settings::get_all();
        $params   = array();
        if ( isset( $settings['similar_min_percentile'] ) && $settings['similar_min_percentile'] !== '' ) {
            $params['min_percentile'] = (string) $settings['similar_min_percentile'];
        }

        $result = $this->client->get_similar( $post_id, $params );
        if ( ! empty( $result['error'] ) ) {
            $this->last_error = array(
                'code'  => (string) $result['error'],
                'class' => (string) ( $result['error_class'] ?? '' ),
            );
        }

        // not_found first: those results also carry error_class 'refused'.
        if ( ! empty( $result['not_found'] ) ) {
            return $this->handle_not_found( $post_id );
        }
        if ( ! is_array( $result['data'] ?? null ) ) {
            $this->record_failure( $post_id );
            return self::FAILED;
        }

        $data = $result['data'];
        self::store( $post_id, array(
            'fetched_at'             => time(),
            'profile'                => $data['profile'] ?? null,
            'threshold'              => $data['threshold'] ?? null,
            'source_standard_clause' => ! empty( $data['source_standard_clause'] ),
            'items'                  => array_values( (array) ( $data['items'] ?? array() ) ),
        ) );
        delete_post_meta( $post_id, '_ai4d_similar_retry' );
        delete_post_meta( $post_id, '_ai4d_resent_404_hash' );
        AI4D_Topics_Extractor::clear_toolkit_down();
        return self::STORED;
    }

    /** The last refresh()'s client error ({code, class}), or null when its call succeeded. */
    public function last_error(): ?array {
        return $this->last_error;
    }

    /**
     * A 404 means the toolkit has no similarity row. If this payload was sent
     * successfully, the toolkit lost its row: re-send once per payload.
     */
    private function handle_not_found( int $post_id ): string {
        $post = get_post( $post_id );
        $hash = $post ? AI4D_Topics_Extractor::payload_hash( $this->extractor->payload( $post ) ) : '';
        $sent = (string) get_post_meta( $post_id, '_ai4d_sent_hash', true );

        // The call itself worked: the toolkit answered.
        delete_post_meta( $post_id, '_ai4d_similar_retry' );
        AI4D_Topics_Extractor::clear_toolkit_down();

        if ( $hash !== '' && $sent === $hash ) {
            if ( (string) get_post_meta( $post_id, '_ai4d_resent_404_hash', true ) === $hash ) {
                self::store_empty( $post_id );
                return self::MISSING_AFTER_RESEND;
            }
            update_post_meta( $post_id, '_ai4d_resent_404_hash', $hash );
            delete_post_meta( $post_id, '_ai4d_sent_hash' );
            return self::RESEND_404;
        }

        self::store_empty( $post_id );
        return self::EMPTY_RESULT;
    }

    private function record_failure( int $post_id ): void {
        $old      = json_decode( (string) get_post_meta( $post_id, '_ai4d_similar_retry', true ), true );
        $attempts = is_array( $old ) ? (int) ( $old['attempts'] ?? 0 ) + 1 : 1;
        $delay    = self::RETRY_DELAYS[ min( $attempts, count( self::RETRY_DELAYS ) ) - 1 ];
        update_post_meta( $post_id, '_ai4d_similar_retry', wp_slash( wp_json_encode( array(
            'attempts' => $attempts,
            'next_at'  => time() + $delay,
            'code'     => $this->last_error['code'] ?? '',
        ) ) ) );
    }

    private static function store( int $post_id, array $value ): void {
        update_post_meta( $post_id, '_ai4d_similar', wp_slash( wp_json_encode( $value ) ) );
    }

    private static function store_empty( int $post_id ): void {
        self::store( $post_id, array(
            'fetched_at'             => time(),
            'profile'                => null,
            'threshold'              => null,
            'source_standard_clause' => false,
            'items'                  => array(),
        ) );
    }

    public static function mark_all_for_refresh(): void {
        update_option( self::REFRESH_OPTION, time(), false );
    }

    public static function get( int $post_id ): ?array {
        $raw = get_post_meta( $post_id, '_ai4d_similar', true );
        if ( ! is_string( $raw ) || $raw === '' ) {
            return null;
        }
        $decoded = json_decode( $raw, true );
        return is_array( $decoded ) ? $decoded : null;
    }

    public static function fetched_at( int $post_id ): int {
        $stored = self::get( $post_id );
        return $stored ? (int) ( $stored['fetched_at'] ?? 0 ) : 0;
    }

    /** No stored value, or one older than the refresh marker; and not waiting on its own retry time. */
    public static function is_due( int $post_id ): bool {
        $retry = json_decode( (string) get_post_meta( $post_id, '_ai4d_similar_retry', true ), true );
        if ( is_array( $retry ) && (int) ( $retry['next_at'] ?? 0 ) > time() ) {
            return false;
        }
        $stored = self::get( $post_id );
        if ( $stored === null ) {
            return true;
        }
        return (int) ( $stored['fetched_at'] ?? 0 ) < (int) get_option( self::REFRESH_OPTION, 0 );
    }

    /**
     * Articles whose payload was re-sent once after a 404 and whose similarity
     * row is still missing (for the status view).
     *
     * @return int[]
     */
    public static function missing_after_resend_ids(): array {
        $ids = get_posts( array(
            'post_type'        => AI4D_Topics_Settings::processed_types(),
            'post_status'      => 'any',
            'posts_per_page'   => -1,
            'fields'           => 'ids',
            'no_found_rows'    => true,
            'suppress_filters' => true,
            'meta_query'       => array( array( 'key' => '_ai4d_resent_404_hash', 'compare' => 'EXISTS' ) ),
        ) );
        $out = array();
        foreach ( $ids as $id ) {
            $id     = (int) $id;
            $resent = (string) get_post_meta( $id, '_ai4d_resent_404_hash', true );
            if ( $resent !== '' && $resent === (string) get_post_meta( $id, '_ai4d_sent_hash', true ) ) {
                $out[] = $id;
            }
        }
        sort( $out );
        return $out;
    }
}
