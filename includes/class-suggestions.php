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

    /** k for both requests; the toolkit scores every candidate before cutting to k. */
    const REQUEST_K       = 100;
    /** Other-consultations items stored, and at most this many per stored group. */
    const OTHER_KEEP      = 30;
    const OTHER_PER_GROUP = 5;
    /** Same-consultation items stored. */
    const SAME_KEEP       = 20;

    private $client;
    private $extractor;
    private $last_error = null;

    public function __construct( ?AI4D_Topics_API_Client $client = null, ?AI4D_Topics_Extractor $extractor = null ) {
        $this->client    = $client ?: new AI4D_Topics_API_Client();
        $this->extractor = $extractor ?: new AI4D_Topics_Extractor( $this->client );
    }

    /**
     * Fetch and store one article's suggestions. Returns one of the class constants' values.
     *
     * Request 1 is the other-consultations list. With the same-consultation
     * switch on and the article in a group, request 2 fetches its own
     * consultation's articles (spec 4.2). Nothing is stored unless every
     * request made succeeded. $with_same = false (the metabox click) makes
     * only request 1 and carries the stored "same" over unchanged.
     */
    public function refresh( int $post_id, bool $with_same = true ): string {
        $this->last_error = null;
        $settings    = AI4D_Topics_Settings::get_all();
        $group       = (string) get_post_meta( $post_id, '_ai4d_group', true );
        $same_wanted = $with_same && ! empty( $settings['similar_same_show'] ) && $group !== '';
        $same_group  = $same_wanted ? $group : null;

        $result = $this->client->get_similar( $post_id, self::request_params( true, (string) ( $settings['similar_min_percentile'] ?? '' ) ) );
        $this->note_error( $result );
        // not_found first: those results also carry error_class 'refused'.
        if ( ! empty( $result['not_found'] ) ) {
            return $this->handle_not_found( $post_id, $same_group );
        }
        if ( ! is_array( $result['data'] ?? null ) ) {
            $this->record_failure( $post_id );
            return self::FAILED;
        }

        $data  = $result['data'];
        $value = array(
            'fetched_at'             => time(),
            'profile'                => $data['profile'] ?? null,
            'threshold'              => $data['threshold'] ?? null,
            'source_standard_clause' => ! empty( $data['source_standard_clause'] ),
            'items'                  => self::keep_other( (array) ( $data['items'] ?? array() ) ),
        );

        if ( $same_wanted && $value['source_standard_clause'] ) {
            // The toolkit would return nothing for request 2 (spec 4.2, step 2).
            $value['same'] = self::empty_same( $group );
        } elseif ( $same_wanted ) {
            $result = $this->client->get_similar( $post_id, self::request_params( false, (string) ( $settings['similar_same_min_percentile'] ?? '' ) ) );
            $this->note_error( $result );
            if ( ! empty( $result['not_found'] ) ) {
                return $this->handle_not_found( $post_id, $same_group );
            }
            if ( ! is_array( $result['data'] ?? null ) ) {
                $this->record_failure( $post_id );
                return self::FAILED;
            }
            $post          = get_post( $post_id );
            $value['same'] = array(
                'fetched_at' => time(),
                'group'      => $group,
                'threshold'  => $result['data']['threshold'] ?? null,
                'items'      => self::keep_same( (array) ( $result['data']['items'] ?? array() ), $group ),
                'neighbours' => $post instanceof WP_Post ? AI4D_Topics_Consultations::neighbours( $post, $group ) : array(),
            );
        } elseif ( ! $with_same ) {
            $old = self::get( $post_id );
            if ( $old !== null && array_key_exists( 'same', $old ) ) {
                $value['same'] = $old['same'];
            }
        }

        self::store( $post_id, $value );
        delete_post_meta( $post_id, '_ai4d_similar_retry' );
        delete_post_meta( $post_id, '_ai4d_resent_404_hash' );
        AI4D_Topics_Extractor::clear_toolkit_down();
        return self::STORED;
    }

    /** Request 1 ($other) excludes the article's own consultation; request 2 does not. Neither caps per group. */
    private static function request_params( bool $other, string $min_percentile ): array {
        $params = array( 'k' => self::REQUEST_K, 'exclude_same_group' => $other, 'max_per_group' => null );
        if ( $min_percentile !== '' ) {
            $params['min_percentile'] = $min_percentile;
        }
        return $params;
    }

    /** Keep a failed call's error; a successful call leaves last_error as it was (null). */
    private function note_error( $result ): void {
        if ( ! empty( $result['error'] ) ) {
            $this->last_error = array(
                'code'  => (string) $result['error'],
                'class' => (string) ( $result['error_class'] ?? '' ),
            );
        }
    }

    /** Toolkit order, at most OTHER_PER_GROUP per group (ungrouped uncapped), at most OTHER_KEEP in all. */
    private static function keep_other( array $items ): array {
        $out    = array();
        $counts = array();
        foreach ( $items as $item ) {
            if ( count( $out ) >= self::OTHER_KEEP ) {
                break;
            }
            $g = is_array( $item ) && isset( $item['group'] ) ? (string) $item['group'] : '';
            if ( $g !== '' ) {
                $counts[ $g ] = ( $counts[ $g ] ?? 0 ) + 1;
                if ( $counts[ $g ] > self::OTHER_PER_GROUP ) {
                    continue;
                }
            }
            $out[] = $item;
        }
        return $out;
    }

    /** The items in $group, in toolkit order, at most SAME_KEEP. */
    private static function keep_same( array $items, string $group ): array {
        $out = array();
        foreach ( $items as $item ) {
            if ( count( $out ) >= self::SAME_KEEP ) {
                break;
            }
            if ( ! is_array( $item ) || ! isset( $item['group'] ) || (string) $item['group'] !== $group ) {
                continue;
            }
            $out[] = array(
                'id'    => (int) ( $item['id'] ?? 0 ),
                'score' => (float) ( $item['score'] ?? 0 ),
                'group' => $group,
            );
        }
        return $out;
    }

    private static function empty_same( string $group ): array {
        return array(
            'fetched_at' => time(),
            'group'      => $group,
            'threshold'  => null,
            'items'      => array(),
            'neighbours' => array(),
        );
    }

    /** The last refresh()'s client error ({code, class}), or null when its call succeeded. */
    public function last_error(): ?array {
        return $this->last_error;
    }

    /**
     * A 404 means the toolkit has no similarity row. If this payload was sent
     * successfully, the toolkit lost its row: re-send once per payload.
     * $same_group (the switch on and the article grouped) makes a stored empty
     * value carry the empty "same", so is_due() does not ask for it every pass.
     */
    private function handle_not_found( int $post_id, ?string $same_group = null ): string {
        $post = get_post( $post_id );
        $hash = $post ? AI4D_Topics_Extractor::payload_hash( $this->extractor->payload( $post ) ) : '';
        $sent = (string) get_post_meta( $post_id, '_ai4d_sent_hash', true );

        // The call itself worked: the toolkit answered.
        delete_post_meta( $post_id, '_ai4d_similar_retry' );
        AI4D_Topics_Extractor::clear_toolkit_down();

        if ( $hash !== '' && $sent === $hash ) {
            if ( (string) get_post_meta( $post_id, '_ai4d_resent_404_hash', true ) === $hash ) {
                self::store_empty( $post_id, $same_group );
                return self::MISSING_AFTER_RESEND;
            }
            update_post_meta( $post_id, '_ai4d_resent_404_hash', $hash );
            delete_post_meta( $post_id, '_ai4d_sent_hash' );
            return self::RESEND_404;
        }

        self::store_empty( $post_id, $same_group );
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

    private static function store_empty( int $post_id, ?string $same_group = null ): void {
        $value = array(
            'fetched_at'             => time(),
            'profile'                => null,
            'threshold'              => null,
            'source_standard_clause' => false,
            'items'                  => array(),
        );
        if ( $same_group !== null ) {
            $value['same'] = self::empty_same( $same_group );
        }
        self::store( $post_id, $value );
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

    /**
     * No stored value, or one older than the refresh marker; or, with the
     * same-consultation switch on and the article grouped, no stored "same"
     * or one older than the marker. Never while waiting on its own retry time.
     * $settings null reads them (the runner may pass its own copy).
     */
    public static function is_due( int $post_id, ?array $settings = null ): bool {
        $retry = json_decode( (string) get_post_meta( $post_id, '_ai4d_similar_retry', true ), true );
        if ( is_array( $retry ) && (int) ( $retry['next_at'] ?? 0 ) > time() ) {
            return false;
        }
        $stored = self::get( $post_id );
        if ( $stored === null ) {
            return true;
        }
        $marker = (int) get_option( self::REFRESH_OPTION, 0 );
        if ( (int) ( $stored['fetched_at'] ?? 0 ) < $marker ) {
            return true;
        }
        $settings = $settings ?? AI4D_Topics_Settings::get_all();
        if ( empty( $settings['similar_same_show'] ) || (string) get_post_meta( $post_id, '_ai4d_group', true ) === '' ) {
            return false;
        }
        $same = $stored['same'] ?? null;
        return ! is_array( $same ) || (int) ( $same['fetched_at'] ?? 0 ) < $marker;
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
