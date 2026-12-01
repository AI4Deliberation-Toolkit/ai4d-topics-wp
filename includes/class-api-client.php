<?php
/**
 * HTTP client for the topic toolkit, called directly or through the AI4D gateway.
 *
 * Wraps wp_remote_post / wp_remote_get for the two calls the plugin makes:
 *   extraction  — extract topics for an article
 *   topic list  — fetch the taxonomy listing
 *
 * The connection mode (AI4D_Topics_Settings::connection(), read on every call) picks the route:
 *   direct:   POST {toolkit}/api/topics/extract-conversation, GET {toolkit}/api/topics;
 *             toolkit key, when set, as X-API-Key.
 *   gateway:  POST {gateway}/api/v1/tools/topic-toolkit/extract with the body wrapped as
 *             {input, options}, GET {gateway}/api/v1/tools/topic-toolkit/taxonomy;
 *             platform key as X-Gateway-Key. The answer's 'output' is the toolkit's body,
 *             so both modes share the same parsing. Errors are 'gateway_…' codes.
 *
 * Both methods return associative arrays with an 'error' key (null on success).
 * This is the only file that knows about the backend's JSON shapes or HTTP
 * mechanics; per spec § Architecture, the rest of the plugin trades in PHP arrays.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AI4D_Topics_API_Client {

    const PATH_EXTRACT  = '/api/topics/extract-conversation';
    const PATH_TAXONOMY = '/api/topics';
    const TOOL_ID       = 'topic-toolkit'; // the toolkit's ID in the gateway's registry
    const TIMEOUT_EXTRACT  = 30; // spec D8: embedding extraction can run several seconds.
    // Above the gateway's own tool timeout, so the plugin sees the gateway's 504 first.
    const TIMEOUT_EXTRACT_GATEWAY = 35;
    const TIMEOUT_TAXONOMY = 2;  // spec D13: render-path budget; fall back to stale on slow backend.
    const TIMEOUT_SIMILAR  = 10; // background path, not the render path (spec §6.6).
    // Response caps (spec §6.0 point 4): a longer answer is cut off, fails to parse and is a failed call.
    const MAX_BYTES          = 1048576; // extract and similar: 1 MB
    const MAX_BYTES_TAXONOMY = 2097152; // topic list: 2 MB
    const SIMILAR_K          = 8;
    const PLATFORM           = 'wordpress-opengov';

    const CLASS_REFUSED     = 'refused';
    const CLASS_UNAVAILABLE = 'unavailable';

    public function extract( int $post_id, string $article_text, array $extra = array() ): array {
        $conn = AI4D_Topics_Settings::connection();
        if ( $conn['error'] !== null ) {
            return self::extract_failure( $conn['error'] );
        }
        $gateway = $conn['mode'] === 'gateway';

        $input = array(
            'platform'   => 'wordpress-opengov',
            'article_id' => $post_id,
            'article'    => $article_text,
            'comments'   => array(),
            'language'   => 'el',
        );
        // Optional fields go after 'language', title before group, only when present,
        // so an empty $extra gives the v0.1.12 body byte for byte.
        foreach ( array( 'title', 'group' ) as $key ) {
            if ( isset( $extra[ $key ] ) && $extra[ $key ] !== '' ) {
                $input[ $key ] = $extra[ $key ];
            }
        }
        if ( $gateway ) {
            $url     = self::gateway_url( $conn['base_url'], 'extract' );
            $body    = array( 'input' => $input, 'options' => array( 'include_labels' => true ) );
            $timeout = self::TIMEOUT_EXTRACT_GATEWAY;
        } else {
            $url     = $conn['base_url'] . self::PATH_EXTRACT . '?include_labels=true';
            $body    = $input;
            $timeout = self::TIMEOUT_EXTRACT;
        }

        $response = wp_remote_post( $url, array(
            'method'  => 'POST',
            'timeout' => $timeout,
            'limit_response_size' => self::MAX_BYTES,
            'headers' => array_merge( array(
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
            ), self::auth_headers( $conn ) ),
            'body'    => wp_json_encode( $body ),
        ) );

        $failure = self::response_failure( $gateway, $response );
        if ( $failure !== null ) {
            return self::extract_failure( $failure[0], $failure[1] );
        }
        $decoded   = self::decode_body( $gateway, $response );
        $malformed = ( $gateway ? 'gateway_' : '' ) . 'malformed_response';
        // Spec §6.0 point 3: a body with neither a 'normalized' list nor a string
        // 'taxonomy_version' is not the toolkit's answer.
        if ( $decoded === null
            || ( ! is_array( $decoded['normalized'] ?? null ) && ! is_string( $decoded['taxonomy_version'] ?? null ) ) ) {
            return self::extract_failure( $malformed, self::CLASS_UNAVAILABLE );
        }

        return array(
            'topics'           => self::parse_extract_body( $decoded ),
            'taxonomy_version' => is_string( $decoded['taxonomy_version'] ?? null ) ? $decoded['taxonomy_version'] : null,
            'error'            => null,
            'error_class'      => null,
        );
    }

    public function get_taxonomy(): array {
        $conn = AI4D_Topics_Settings::connection();
        if ( $conn['error'] !== null ) {
            return self::taxonomy_failure( $conn['error'] );
        }
        $gateway = $conn['mode'] === 'gateway';

        // The renderer owns both caches (the transient and the stale option). The
        // client reads only the stale option, only to attach If-None-Match: the
        // renderer calls us after the transient has expired, so the transient
        // never holds the ETag at this point.
        $stale = get_option( AI4D_Topics_Renderer::STALE_OPTION, null );
        $headers = array();
        if ( is_array( $stale ) && ! empty( $stale['etag'] ) ) {
            $headers['If-None-Match'] = $stale['etag'];
        }
        $headers['Accept'] = 'application/json';
        // The Runpod proxy turns the ETag weak (W/) when it compresses the answer,
        // and the toolkit compares If-None-Match exactly; ask for it uncompressed.
        $headers['Accept-Encoding'] = 'identity';
        $headers = array_merge( $headers, self::auth_headers( $conn ) );

        $url = $gateway
            ? self::gateway_url( $conn['base_url'], 'taxonomy' ) . '?language=el'
            : $conn['base_url'] . self::PATH_TAXONOMY . '?language=el';

        $response = wp_remote_get( $url, array(
            'method'  => 'GET',
            'timeout' => self::TIMEOUT_TAXONOMY,
            'limit_response_size' => self::MAX_BYTES_TAXONOMY,
            'headers' => $headers,
        ) );

        if ( ! is_wp_error( $response ) && (int) wp_remote_retrieve_response_code( $response ) === 304 ) {
            return array( 'payload' => null, 'etag' => null, 'not_modified' => true, 'error' => null, 'error_class' => null );
        }
        $failure = self::response_failure( $gateway, $response );
        if ( $failure !== null ) {
            return self::taxonomy_failure( $failure[0], $failure[1] );
        }

        $decoded = self::decode_body( $gateway, $response );
        // Spec §6.0 point 3, same rule as extract: a body with none of the expected
        // fields must not replace the cached list with an empty one.
        if ( $decoded === null
            || ( ! is_array( $decoded['parents'] ?? null ) && ! is_array( $decoded['leaves'] ?? null )
                && ! is_string( $decoded['version'] ?? null ) ) ) {
            return self::taxonomy_failure( ( $gateway ? 'gateway_' : '' ) . 'malformed_response', self::CLASS_UNAVAILABLE );
        }

        $etag = wp_remote_retrieve_header( $response, 'etag' );
        return array(
            'payload'      => self::parse_taxonomy_body( $decoded ),
            'etag'         => $etag ?: null,
            'not_modified' => false,
            'error'        => null,
            'error_class'  => null,
        );
    }

    /**
     * Suggestions for an article (spec §6.6). Never throws.
     *
     * @param array $params Optional:
     *   'min_percentile' (string);
     *   'k' (int, clamped 1..100, default SIMILAR_K);
     *   'exclude_same_group' (bool, default true; sent only when true);
     *   'max_per_group' (?int; key absent = 1, present with null = not sent).
     * @return array{data: ?array, error: ?string, error_class: ?string, not_found: bool}
     *   data = {profile: ?string, threshold: ?float, source_standard_clause: bool,
     *           items: [{id: int, score: float, group: ?string}]}
     *   not_found: the toolkit has no similarity row for the article (gateway: only
     *   gateway_TOOL_ERROR_404; direct: a 404 with a JSON-object body).
     */
    public function get_similar( int $post_id, array $params = array() ): array {
        $conn = AI4D_Topics_Settings::connection();
        if ( $conn['error'] !== null ) {
            return self::similar_failure( $conn['error'], self::CLASS_UNAVAILABLE, false );
        }
        $gateway = $conn['mode'] === 'gateway';

        $query = array();
        if ( $gateway ) {
            $query['platform']   = self::PLATFORM;
            $query['article_id'] = (string) $post_id;
        }
        $k = isset( $params['k'] ) ? (int) $params['k'] : self::SIMILAR_K;
        $query['k'] = (string) max( 1, min( 100, $k ) );
        if ( ! array_key_exists( 'exclude_same_group', $params ) || $params['exclude_same_group'] ) {
            $query['exclude_same_group'] = 'true';
        }
        $max_per_group = array_key_exists( 'max_per_group', $params ) ? $params['max_per_group'] : 1;
        if ( $max_per_group !== null ) {
            $query['max_per_group'] = (string) (int) $max_per_group;
        }
        if ( isset( $params['min_percentile'] ) && $params['min_percentile'] !== '' ) {
            $query['min_percentile'] = (string) $params['min_percentile'];
        }
        $query = array_map( 'rawurlencode', $query );

        $base = $gateway
            ? self::gateway_url( $conn['base_url'], 'similar-articles' )
            : $conn['base_url'] . '/api/articles/' . self::PLATFORM . '/' . $post_id . '/similar';
        $url = add_query_arg( $query, $base );

        $response = wp_remote_get( $url, array(
            'method'  => 'GET',
            'timeout' => self::TIMEOUT_SIMILAR,
            'limit_response_size' => self::MAX_BYTES,
            'headers' => array_merge( array(
                'Accept'          => 'application/json',
                'Accept-Encoding' => 'identity',
            ), self::auth_headers( $conn ) ),
        ) );

        $failure = self::response_failure( $gateway, $response );
        if ( $failure !== null ) {
            return self::similar_failure( $failure[0], $failure[1], self::is_not_found( $gateway, $failure[0], $response ) );
        }
        $decoded = self::decode_body( $gateway, $response );
        if ( $decoded === null || ! is_array( $decoded['results'] ?? null ) ) {
            return self::similar_failure( ( $gateway ? 'gateway_' : '' ) . 'malformed_response', self::CLASS_UNAVAILABLE, false );
        }

        $items = array();
        foreach ( $decoded['results'] as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            $id    = $item['article_id'] ?? null;
            $score = $item['score'] ?? null;
            $group = $item['group'] ?? null;
            if ( is_string( $id ) ) {
                if ( ! ctype_digit( $id ) ) {
                    continue;
                }
                $id = (int) $id;
            } elseif ( ! is_int( $id ) || $id < 0 ) {
                continue;
            }
            if ( ! is_int( $score ) && ! is_float( $score ) && ! ( is_string( $score ) && is_numeric( $score ) ) ) {
                continue;
            }
            if ( $group !== null && ! is_string( $group ) && ! is_int( $group ) && ! is_float( $group ) ) {
                continue;
            }
            $items[] = array(
                'id'    => $id,
                'score' => (float) $score,
                'group' => $group === null ? null : (string) $group,
            );
        }

        $threshold = $decoded['threshold'] ?? null;
        return array(
            'data' => array(
                'profile'                => is_string( $decoded['profile'] ?? null ) ? $decoded['profile'] : null,
                'threshold'              => ( is_int( $threshold ) || is_float( $threshold ) ) ? (float) $threshold : null,
                'source_standard_clause' => ( $decoded['source_standard_clause'] ?? false ) === true,
                'items'                  => $items,
            ),
            'error'       => null,
            'error_class' => null,
            'not_found'   => false,
        );
    }

    /**
     * Error code for a non-2xx answer from the gateway, from its error shape
     * {"error": {"source", "code", "message", "tool_status"?, …}}:
     *   gateway_<CODE>                  e.g. gateway_UNAUTHORIZED, gateway_TOOL_TIMEOUT
     *   gateway_TOOL_ERROR_<tool_status> the toolkit refused or failed, with its status
     *   gateway_<http status>           anything else: not the gateway's error shape (e.g.
     *                                   the proxy's HTML page when the pod is down), an
     *                                   unexpected code, or TOOL_ERROR without a tool_status
     * Never echoes body text beyond a code matching ^[A-Z_]{1,40}.
     */
    public static function gateway_error_code( int $status, string $body ): string {
        $decoded = json_decode( $body, true );
        $error   = ( is_array( $decoded ) && is_array( $decoded['error'] ?? null ) ) ? $decoded['error'] : array();
        $code    = is_string( $error['code'] ?? null ) ? $error['code'] : '';

        if ( ! preg_match( '/^[A-Z_]{1,40}\z/', $code ) ) {
            return 'gateway_' . $status;
        }
        if ( $code === 'TOOL_ERROR' ) {
            return is_int( $error['tool_status'] ?? null )
                ? 'gateway_TOOL_ERROR_' . $error['tool_status']
                : 'gateway_' . $status;
        }
        return 'gateway_' . $code;
    }

    private static function gateway_url( string $base_url, string $operation ): string {
        return $base_url . '/api/v1/tools/' . self::TOOL_ID . '/' . $operation;
    }

    private static function auth_headers( array $conn ): array {
        if ( $conn['mode'] === 'gateway' ) {
            return array( 'X-Gateway-Key' => $conn['key'] );
        }
        // Direct: the toolkit has no key yet; send one only when it's set.
        return $conn['key'] !== '' ? array( 'X-API-Key' => $conn['key'] ) : array();
    }

    /**
     * Null when $response is a 2xx answer; else array( error code, error class ).
     * Handles transport errors, non-2xx statuses (via status_error_code()).
     */
    private static function response_failure( bool $gateway, $response ): ?array {
        if ( is_wp_error( $response ) ) {
            $error = ( $gateway ? 'gateway_' : '' ) . $response->get_error_code();
            return array( $error, self::classify( $gateway, 0, '', $error ) );
        }
        // (int): WP returns '' when a pre_http_request filter gives no status.
        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( $code >= 200 && $code < 300 ) {
            return null;
        }
        $error = self::status_error_code( $gateway, $code, $response );
        return array( $error, self::classify( $gateway, $code, (string) wp_remote_retrieve_body( $response ), $error ) );
    }

    /**
     * 'refused' (the toolkit rejected this article: gateway_TOOL_ERROR_4xx, or in
     * direct mode a 4xx whose body is a JSON object, the toolkit's error shape) or
     * 'unavailable' (everything else: transport errors, 5xx, HTML pages, gateway
     * 4xx of the gateway's own, unparsable 2xx). Decision 4.
     */
    private static function classify( bool $gateway, int $status, string $body, string $error ): string {
        if ( $gateway ) {
            return preg_match( '/^gateway_TOOL_ERROR_4\d\d\z/', $error ) ? self::CLASS_REFUSED : self::CLASS_UNAVAILABLE;
        }
        if ( $status >= 400 && $status < 500 && is_object( json_decode( $body ) ) ) {
            return self::CLASS_REFUSED;
        }
        return self::CLASS_UNAVAILABLE;
    }

    /** The toolkit's own 404 (no similarity row), not a gateway or proxy 404. */
    private static function is_not_found( bool $gateway, string $error, $response ): bool {
        if ( $gateway ) {
            return $error === 'gateway_TOOL_ERROR_404';
        }
        return ! is_wp_error( $response )
            && (int) wp_remote_retrieve_response_code( $response ) === 404
            && is_object( json_decode( (string) wp_remote_retrieve_body( $response ) ) );
    }

    private static function status_error_code( bool $gateway, int $code, $response ): string {
        return $gateway
            ? self::gateway_error_code( $code, (string) wp_remote_retrieve_body( $response ) )
            : 'backend_' . $code;
    }

    /**
     * The toolkit's JSON body as an array, or null if malformed. Via the gateway
     * the body is the envelope and the toolkit's body is its array 'output'.
     */
    private static function decode_body( bool $gateway, $response ): ?array {
        $decoded = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( $gateway ) {
            $decoded = ( is_array( $decoded ) && is_array( $decoded['output'] ?? null ) ) ? $decoded['output'] : null;
        }
        return is_array( $decoded ) ? $decoded : null;
    }

    /** Failures that happen before any request (not configured) are 'unavailable'. */
    private static function extract_failure( string $error, string $class = self::CLASS_UNAVAILABLE ): array {
        return array( 'topics' => array(), 'taxonomy_version' => null, 'error' => $error, 'error_class' => $class );
    }

    private static function taxonomy_failure( string $error, string $class = self::CLASS_UNAVAILABLE ): array {
        return array( 'payload' => null, 'etag' => null, 'not_modified' => false, 'error' => $error, 'error_class' => $class );
    }

    private static function similar_failure( string $error, string $class, bool $not_found ): array {
        return array( 'data' => null, 'error' => $error, 'error_class' => $class, 'not_found' => $not_found );
    }

    private static function parse_extract_body( array $decoded ): array {
        // Backend returns {normalized: [{topic_id, score, raw_score, label?, parent?}], ...}.
        // Translate to the plugin's internal shape {topics: [{slug, score, kind, parent}]} so
        // the renderer/admin can keep using the simpler vocabulary.
        $normalized = is_array( $decoded['normalized'] ?? null ) ? $decoded['normalized'] : array();
        $topics = array();
        foreach ( $normalized as $item ) {
            // Spec §6.0 point 3: topic_id a non-empty string, score numeric, parent a
            // string or null; anything else is dropped (never used as a key or in
            // string functions before this check).
            if ( ! is_array( $item )
                || ! is_string( $item['topic_id'] ?? null ) || $item['topic_id'] === ''
                || ! is_numeric( $item['score'] ?? null ) || is_string( $item['score'] )
                || ( isset( $item['parent'] ) && ! is_string( $item['parent'] ) ) ) {
                continue;
            }
            $parent = ( isset( $item['parent'] ) && $item['parent'] !== '' ) ? $item['parent'] : null;
            $topics[] = array(
                'slug'   => $item['topic_id'],
                'score'  => $item['score'],
                'kind'   => $parent === null ? 'parent' : 'leaf',
                'parent' => $parent,
                // Backend returns localized labels when include_labels=true (we always
                // send it). Storing the label here means the metabox can render Greek
                // text immediately on first admin view, without waiting for the
                // taxonomy transient to be populated by the first public-page load.
                'label'  => ( isset( $item['label'] ) && is_string( $item['label'] ) ) ? $item['label'] : null,
            );
        }

        // The backend only emits leaf slugs (see taxonomy_data.py header comment) but the
        // renderer's hierarchy / parents_only views need explicit parent records. Synthesize
        // one parent record per unique parent slug referenced by the leaves. The renderer's
        // resolve_label() then joins each synthesized parent against the cached taxonomy
        // listing for its localized label. First-encounter order preserves "best parent first"
        // because the backend returns leaves score-sorted descending.
        $seen_parents = array();
        foreach ( $topics as $t ) {
            if ( ( $t['kind'] ?? '' ) === 'parent' ) {
                $seen_parents[ $t['slug'] ] = true;
            }
        }
        $parent_records = array();
        foreach ( $topics as $leaf ) {
            if ( ( $leaf['kind'] ?? '' ) !== 'leaf' ) {
                continue;
            }
            $parent_slug = $leaf['parent'];
            if ( ! $parent_slug || isset( $seen_parents[ $parent_slug ] ) ) {
                continue;
            }
            $seen_parents[ $parent_slug ] = true;
            $parent_records[] = array(
                'slug'   => $parent_slug,
                'score'  => $leaf['score'],
                'kind'   => 'parent',
                'parent' => null,
                // Synthesized parents have no label from the extract response; the
                // renderer resolves them via the taxonomy transient at render time.
                'label'  => null,
            );
        }
        return array_merge( $parent_records, $topics );
    }

    private static function parse_taxonomy_body( array $decoded ): array {
        // Backend returns {version, language, parents: {slug: label}, leaves: {slug: label}, hierarchy: {leaf: parent}}.
        // Flatten parents + leaves into a single 'topics' array of {slug, label} so the renderer's
        // resolve_label() (which iterates $taxonomy['topics']) finds both.
        // Only string keys with string values are kept (spec §6.0 point 3). PHP turns
        // numeric-string keys into ints when decoding, so an int key counts as its string.
        $strings = function ( $map ): array {
            $out = array();
            if ( is_array( $map ) ) {
                foreach ( $map as $key => $value ) {
                    if ( is_string( $value ) ) {
                        $out[ (string) $key ] = $value;
                    }
                }
            }
            return $out;
        };
        $topics = array();
        foreach ( array( 'parents', 'leaves' ) as $group ) {
            foreach ( $strings( $decoded[ $group ] ?? null ) as $slug => $label ) {
                $topics[] = array( 'slug' => (string) $slug, 'label' => $label );
            }
        }
        return array(
            'topics'    => $topics,
            'hierarchy' => $strings( $decoded['hierarchy'] ?? null ),
            'version'   => is_string( $decoded['version'] ?? null ) ? $decoded['version'] : null,
            'language'  => is_string( $decoded['language'] ?? null ) ? $decoded['language'] : null,
        );
    }
}
