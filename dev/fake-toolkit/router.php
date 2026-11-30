<?php
/**
 * Dev only: a fake topic toolkit for the local end-to-end check
 * (dev/wp-local). Not shipped: scripts/build-zip.sh doesn't copy dev/.
 *
 *   php -S 0.0.0.0:8000 router.php      (the fake-toolkit service in dev/wp-local)
 *
 * Answers the direct-mode routes in the toolkit's own shapes
 * (ai4d-topic-toolkit topic_extraction/views.py):
 *   POST /api/topics/extract-conversation        201, a fixed `normalized` list
 *   GET  /api/topics                             a 2-topic taxonomy, ETag + 304
 *   GET  /api/articles/wordpress-opengov/{id}/similar
 *                                                up to 3 items from the IDs it has
 *                                                seen, threshold 0.4; 404 for an ID
 *                                                it has not seen
 *   GET  /health                                 {"ok": true}, in every mode (for
 *                                                check-sandbox.sh)
 *
 * Behaviour comes from mode.txt next to this file (missing or unknown = ok):
 *   ok           as above
 *   slow         sleep 40 s, then answer as ok (past every plugin timeout)
 *   500          500 with the toolkit's JSON error body (unavailable)
 *   400          400 with the toolkit's JSON error body (refused)
 *   nothreshold  as ok, but similar answers with "threshold": null
 *
 * State, since php -S keeps none between requests (all gitignored):
 *   seen.json    {article_id: group|null} from every extract it answered
 *   access.log   one line per request
 */

// Dev only: answer nothing outside PHP's built-in server (php -S), so a copy
// that ends up in a built plugin is inert.
if ( PHP_SAPI !== 'cli-server' ) {
    http_response_code( 404 );
    exit;
}


const TAXONOMY_VERSION = 'fake-1';
const THRESHOLD        = 0.4;
const SIMILAR_ITEMS    = 3;

$dir    = __DIR__;
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri    = $_SERVER['REQUEST_URI'] ?? '/';
$path   = (string) parse_url( $uri, PHP_URL_PATH );
$mode   = fake_mode( $dir );
$status = 200;

try {
    $status = fake_route( $dir, $method, $path, $mode );
} catch ( \Throwable $e ) {
    $status = fake_json( 500, array( 'detail' => 'Fake toolkit error.', 'error' => $e->getMessage() ) );
} finally {
    @file_put_contents(
        $dir . '/access.log',
        sprintf( "%s %s %s mode=%s status=%d\n", gmdate( 'Y-m-d\TH:i:s\Z' ), $method, $uri, $mode, $status ),
        FILE_APPEND | LOCK_EX
    );
}
return true;

function fake_mode( string $dir ): string {
    $mode = is_readable( $dir . '/mode.txt' ) ? trim( (string) file_get_contents( $dir . '/mode.txt' ) ) : '';
    return in_array( $mode, array( 'ok', 'slow', '500', '400', 'nothreshold' ), true ) ? $mode : 'ok';
}

/** Answers the request; returns the HTTP status sent. */
function fake_route( string $dir, string $method, string $path, string $mode ): int {
    if ( $method === 'GET' && $path === '/health' ) {
        return fake_json( 200, array( 'ok' => true, 'mode' => $mode ) );
    }

    $extract  = $method === 'POST' && $path === '/api/topics/extract-conversation';
    $taxonomy = $method === 'GET' && $path === '/api/topics';
    $similar  = $method === 'GET' && preg_match( '#^/api/articles/([^/]+)/([^/]+)/similar$#', $path, $m );
    if ( ! $extract && ! $taxonomy && ! $similar ) {
        // Django's own 404 for an unknown URL is an HTML page, not JSON.
        http_response_code( 404 );
        header( 'Content-Type: text/html' );
        echo '<h1>Not Found</h1>';
        return 404;
    }

    if ( $mode === 'slow' ) {
        sleep( 40 );
    } elseif ( $mode === '500' ) {
        return fake_json( 500, array( 'detail' => 'Topic extraction failed.', 'error' => 'fake toolkit in mode 500' ) );
    } elseif ( $mode === '400' ) {
        return fake_json( 400, array( 'error' => 'fake toolkit in mode 400' ) );
    }

    if ( $extract ) {
        return fake_extract( $dir );
    }
    if ( $taxonomy ) {
        return fake_taxonomy();
    }
    return fake_similar( $dir, rawurldecode( $m[1] ), rawurldecode( $m[2] ), $mode );
}

function fake_extract( string $dir ): int {
    $data = json_decode( (string) file_get_contents( 'php://input' ), true );
    if ( ! is_array( $data ) ) {
        $data = array();
    }
    $missing = array();
    foreach ( array( 'article_id', 'platform', 'article' ) as $field ) {
        if ( empty( $data[ $field ] ) ) {
            $missing[] = $field;
        }
    }
    if ( $missing ) {
        return fake_json( 400, array( 'error' => "Missing required fields: ['" . implode( "', '", $missing ) . "']" ) );
    }

    $id    = (string) $data['article_id'];
    $group = $data['group'] ?? null;
    $group = ( is_string( $group ) && trim( $group ) !== '' ) || is_int( $group ) ? (string) $group : null;
    fake_update_seen( $dir, $id, $group );

    return fake_json( 201, array(
        'id'               => sprintf( '00000000-0000-4000-8000-%012d', (int) $id ),
        'article_id'       => $id,
        'platform'         => (string) $data['platform'],
        'language'         => 'el',
        'language_source'  => isset( $data['language'] ) ? 'explicit' : 'detected',
        'normalized'       => array(
            array(
                'topic_id'  => 'fake-leaf',
                'score'     => 0.82,
                'raw_score' => 0.61,
                'label'     => 'Διαφάνεια',
                'parent'    => 'fake-parent',
            ),
        ),
        'backend'          => 'fake',
        'computed_at'      => gmdate( 'Y-m-d\TH:i:s+00:00' ),
        'taxonomy_version' => TAXONOMY_VERSION,
    ) );
}

function fake_taxonomy(): int {
    $etag = '"' . TAXONOMY_VERSION . '-el"';
    if ( ( $_SERVER['HTTP_IF_NONE_MATCH'] ?? '' ) === $etag ) {
        http_response_code( 304 );
        header( 'ETag: ' . $etag );
        return 304;
    }
    header( 'ETag: ' . $etag );
    header( 'Cache-Control: public, max-age=300' );
    return fake_json( 200, array(
        'version'   => TAXONOMY_VERSION,
        'language'  => 'el',
        'parents'   => array( 'fake-parent' => 'Δημόσια διοίκηση' ),
        'leaves'    => array( 'fake-leaf' => 'Διαφάνεια' ),
        'hierarchy' => array( 'fake-leaf' => 'fake-parent' ),
    ) );
}

/** Up to 3 seen IDs, honouring k, exclude_same_group and max_per_group as the toolkit does. */
function fake_similar( string $dir, string $platform, string $id, string $mode ): int {
    $seen = fake_read_seen( $dir );
    if ( ! array_key_exists( $id, $seen ) ) {
        return fake_json( 404, array( 'detail' => 'Not found.' ) );
    }

    $k             = isset( $_GET['k'] ) ? (int) $_GET['k'] : 10;
    $exclude_group = ( $_GET['exclude_same_group'] ?? '' ) === 'true';
    $max_per_group = isset( $_GET['max_per_group'] ) ? max( 1, (int) $_GET['max_per_group'] ) : null;
    $own_group     = $seen[ $id ];

    $candidates = array_keys( $seen );
    sort( $candidates, SORT_NATURAL );
    $results  = array();
    $per      = array();
    $score    = 0.9;
    foreach ( $candidates as $other ) {
        $other = (string) $other;
        $group = $seen[ $other ];
        if ( $other === $id || ( $exclude_group && $own_group !== null && $group === $own_group ) ) {
            continue;
        }
        if ( $max_per_group !== null && $group !== null ) {
            $per[ $group ] = ( $per[ $group ] ?? 0 ) + 1;
            if ( $per[ $group ] > $max_per_group ) {
                continue;
            }
        }
        $results[] = array(
            'platform'   => $platform,
            'article_id' => $other,
            'language'   => 'el',
            'score'      => round( $score, 2 ),
            'raw_score'  => round( $score - 0.1, 2 ),
            'z_score'    => round( ( $score - 0.5 ) * 10, 2 ),
            'group'      => $group,
        );
        $score -= 0.1;
        if ( count( $results ) >= min( SIMILAR_ITEMS, max( 1, $k ) ) ) {
            break;
        }
    }

    return fake_json( 200, array(
        'platform'               => $platform,
        'article_id'             => $id,
        'count'                  => count( $results ),
        'profile'                => 'fake-profile',
        'source_standard_clause' => false,
        'threshold'              => $mode === 'nothreshold' ? null : THRESHOLD,
        'results'                => $results,
    ) );
}

/** Read under a shared lock, so a write in progress can't look like an empty file. */
function fake_read_seen( string $dir ): array {
    $fh = @fopen( $dir . '/seen.json', 'r' );
    if ( ! $fh ) {
        return array();
    }
    flock( $fh, LOCK_SH );
    $seen = json_decode( (string) stream_get_contents( $fh ), true );
    flock( $fh, LOCK_UN );
    fclose( $fh );
    return is_array( $seen ) ? $seen : array();
}

/** Read-modify-write under a lock (php -S may run several workers). */
function fake_update_seen( string $dir, string $id, ?string $group ): void {
    $fh = fopen( $dir . '/seen.json', 'c+' );
    if ( ! $fh ) {
        return;
    }
    flock( $fh, LOCK_EX );
    $seen        = json_decode( (string) stream_get_contents( $fh ), true );
    $seen        = is_array( $seen ) ? $seen : array();
    $seen[ $id ] = $group;
    ftruncate( $fh, 0 );
    rewind( $fh );
    fwrite( $fh, json_encode( $seen, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT ) );
    fflush( $fh );
    flock( $fh, LOCK_UN );
    fclose( $fh );
}

function fake_json( int $status, array $body ): int {
    http_response_code( $status );
    header( 'Content-Type: application/json' );
    echo json_encode( $body, JSON_UNESCAPED_UNICODE );
    return $status;
}
