<?php
/**
 * Renderer — the_content filter, label resolution, HTML building.
 *
 * Per spec § Flows (Render) and § Safety invariants.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AI4D_Topics_Renderer {

    const TRANSIENT_KEY = 'ai4d_topics_taxonomy';
    const STALE_OPTION  = 'ai4d_topics_taxonomy_stale';
    const TTL_SECONDS   = HOUR_IN_SECONDS;
    const BACKOFF_SECONDS = 300; // after a failed fetch, serve the stale list this long before retrying

    private $api_client;

    public function __construct( ?AI4D_Topics_API_Client $api_client = null ) {
        $this->api_client = $api_client ?: new AI4D_Topics_API_Client();
    }

    /**
     * Read-only: never touches the network. Fresh transient, else the stale
     * option payload, else an empty list. A missing transient schedules a
     * background refresh (event ai4d_topics_taxonomy_refresh).
     */
    public function load_taxonomy(): array {
        $cached = get_transient( self::TRANSIENT_KEY );
        if ( is_array( $cached ) && isset( $cached['payload'] ) ) {
            return $cached['payload'];
        }

        self::schedule_taxonomy_refresh();

        $stale = get_option( self::STALE_OPTION, null );
        if ( is_array( $stale ) && isset( $stale['payload'] ) && is_array( $stale['payload'] ) ) {
            return $stale['payload'];
        }
        return array( 'topics' => array() );
    }

    /**
     * One taxonomy refresh event now, if none is scheduled. Runs inside renders
     * and saves, so it never throws.
     *
     * Before writing, the cron cache is refreshed and checked again: core writes
     * the whole cron array from this request's copy, which in a long request
     * (or mid runner pass) can miss an event another request added (decision 9).
     * The cached check comes first, so pages with the event scheduled never drop
     * the options cache.
     */
    public static function schedule_taxonomy_refresh(): void {
        try {
            if ( ! wp_next_scheduled( 'ai4d_topics_taxonomy_refresh' ) ) {
                if ( class_exists( 'AI4D_Topics_Runner' ) ) {
                    AI4D_Topics_Runner::refresh_cron_cache();
                    if ( wp_next_scheduled( 'ai4d_topics_taxonomy_refresh' ) ) {
                        return;
                    }
                }
                wp_schedule_single_event( time(), 'ai4d_topics_taxonomy_refresh' );
            }
        } catch ( \Throwable $e ) {
            // Best effort: the next render or extract tries again.
        }
    }

    /**
     * The cron handler: fetch (ETag / 304 / backoff / stale fallback) and fill
     * the caches. Returns the payload; the event ignores it. Never throws.
     */
    public function refresh_taxonomy(): array {
        try {
            // Fetch from backend. Defensive merge so a future client-side refactor
            // that drops a key doesn't cause PHP notices here.
            $result = array_merge(
                array( 'payload' => null, 'etag' => null, 'not_modified' => false, 'error' => 'unknown' ),
                $this->api_client->get_taxonomy()
            );

            if ( $result['not_modified'] === true ) {
                // 304 means our cached etag is still valid; reuse the stale option.
                $stale = get_option( self::STALE_OPTION, null );
                if ( is_array( $stale ) && isset( $stale['payload'] ) ) {
                    set_transient( self::TRANSIENT_KEY, $stale, self::TTL_SECONDS );
                    return $stale['payload'];
                }
                // Pathological: the client takes If-None-Match from the stale option, so
                // this is reached only if the server answered 304 to a request that
                // carried no matching ETag (or the option vanished in between). Clear
                // the transient so the next request repopulates both stores via a 200.
                delete_transient( self::TRANSIENT_KEY );
                return array( 'topics' => array() );
            }

            if ( $result['error'] === null && is_array( $result['payload'] ) ) {
                $entry = array( 'payload' => $result['payload'], 'etag' => $result['etag'] );
                set_transient( self::TRANSIENT_KEY, $entry, self::TTL_SECONDS );
                update_option( self::STALE_OPTION, $entry, false );
                return $result['payload'];
            }

            // Backend error → stale fallback, and back off: serve the stale entry
            // from the transient for BACKOFF_SECONDS so an outage costs at most one
            // slow render per backoff period. With nothing cached, keep retrying so
            // the first good answer fills the cache.
            $stale = get_option( self::STALE_OPTION, null );
            if ( is_array( $stale ) && isset( $stale['payload'] ) ) {
                set_transient( self::TRANSIENT_KEY, $stale, self::BACKOFF_SECONDS );
                return $stale['payload'];
            }

            // No cache at all → empty (renderer will fall back to slug-as-label).
            return array( 'topics' => array() );
        } catch ( \Throwable $e ) {
            $this->log_render_error( 0, 'taxonomy refresh exception: ' . $e->getMessage() );
            return array( 'topics' => array() );
        }
    }

    /**
     * Resolve a topic slug to its localized label.
     *
     * Lookup order:
     *   1. $stored_label — the label the backend returned in the extract response
     *      (already localized, available for leaves immediately after extraction).
     *   2. Taxonomy transient — populated on first public-page render; used for
     *      parent slugs (which the backend doesn't include in extract responses)
     *      and as a fallback if the stored label was missing.
     *   3. The slug itself — last-resort fallback so renders never break.
     */
    public function resolve_label( string $slug, array $taxonomy, ?string $stored_label = null ): string {
        if ( $stored_label !== null && $stored_label !== '' ) {
            return $stored_label;
        }
        foreach ( $taxonomy['topics'] ?? array() as $t ) {
            if ( isset( $t['slug'] ) && $t['slug'] === $slug ) {
                return $t['label'] ?? $slug;
            }
        }
        return $slug;
    }

    public function build_html( array $topics, array $taxonomy, array $settings ): string {
        if ( empty( $topics ) ) {
            return '';
        }

        // Filter to above-threshold topics. Synthesized parents carry their top
        // leaf's score (api-client groups leaves by parent and the backend sorts
        // by score desc), so a parent only survives the filter if at least one
        // of its leaves does. The hierarchy view's "drop parent with no leaves"
        // logic is then implicit — they're already gone.
        $min_score = isset( $settings['display_min_score'] ) ? (float) $settings['display_min_score'] : 0.0;
        if ( $min_score > 0.0 ) {
            $topics = array_values( array_filter( $topics, function ( $t ) use ( $min_score ) {
                return (float) ( $t['score'] ?? 0 ) >= $min_score;
            } ) );
            if ( empty( $topics ) ) {
                return '';
            }
        }

        $shape       = $settings['display_shape'];
        $top_n       = (int) $settings['display_top_n'];
        $header_html = $this->build_header_html( $settings );

        switch ( $shape ) {
            case 'chips':
                return $this->render_chips( $topics, $taxonomy, $top_n, $header_html );
            case 'parents_only':
                return $this->render_parents_only( $topics, $taxonomy, $header_html );
            case 'hierarchy':
                return $this->render_hierarchy( $topics, $taxonomy, $header_html );
            case 'compact':
            default:
                return $this->render_compact( $topics, $taxonomy, $header_html );
        }
    }

    /**
     * Build the header HTML once for all display shapes. Includes an optional
     * "AI-generated" disclosure inline with the header so visitors know the
     * topic list isn't editorially curated. Empty disclosure text hides it.
     */
    private function build_header_html( array $settings ): string {
        if ( empty( $settings['display_show_header'] ) ) {
            return '';
        }
        $header_text = (string) ( $settings['display_header_text'] ?? '' );
        if ( $header_text === '' ) {
            return '';
        }
        $disclosure_text = (string) ( $settings['display_ai_disclosure_text'] ?? '' );
        $disclosure_html = $disclosure_text !== ''
            ? ' <span class="ai4d-topics-ai-disclosure">' . esc_html( $disclosure_text ) . '</span>'
            : '';
        return '<h3 class="ai4d-topics-header">' . esc_html( $header_text ) . $disclosure_html . '</h3>';
    }

    private function render_chips( array $topics, array $taxonomy, int $top_n, string $header_html ): string {
        $leaves = array_values( array_filter( $topics, function ( $t ) {
            return ( $t['kind'] ?? 'leaf' ) === 'leaf';
        } ) );
        $leaves = array_slice( $leaves, 0, $top_n );

        if ( empty( $leaves ) ) {
            return '';
        }

        $items = array();
        foreach ( $leaves as $leaf ) {
            $label = $this->resolve_label( $leaf['slug'], $taxonomy, $leaf['label'] ?? null );
            $items[] = '<span class="ai4d-topics-chip">' . esc_html( $label ) . '</span>';
        }

        return '<div class="ai4d-topics-block ai4d-topics-chips">' . $header_html . implode( ' ', $items ) . '</div>';
    }

    private function render_parents_only( array $topics, array $taxonomy, string $header_html ): string {
        $parents = array_values( array_filter( $topics, function ( $t ) {
            return ( $t['kind'] ?? '' ) === 'parent';
        } ) );

        if ( empty( $parents ) ) {
            return '';
        }

        $items = array();
        foreach ( $parents as $p ) {
            // Parents are synthesized by api-client and have no stored label; resolve
            // via taxonomy cache (or fall back to slug if cache is empty).
            $label = $this->resolve_label( $p['slug'], $taxonomy );
            $items[] = '<span class="ai4d-topics-chip">' . esc_html( $label ) . '</span>';
        }

        return '<div class="ai4d-topics-block ai4d-topics-parents-only">' . $header_html . implode( ' ', $items ) . '</div>';
    }

    /**
     * True only for the post the page is about, inside its main loop. Excludes
     * excerpts, widgets, related-post blocks and other plugins' loops.
     */
    public function is_main_article( $post ): bool {
        return is_singular()
            && in_the_loop()
            && is_main_query()
            && $post instanceof WP_Post
            && get_queried_object_id() === $post->ID;
    }

    /**
     * Log a render-path failure, once per message per 10 minutes. Never throws.
     */
    public function log_render_error( int $post_id, string $message ): void {
        try {
            $key = 'ai4d_topics_render_err_' . md5( $message );
            if ( get_transient( $key ) ) {
                return;
            }
            set_transient( $key, 1, 600 );
            if ( class_exists( 'AI4D_Topics_Log' ) ) {
                AI4D_Topics_Log::append( 'render_error', $post_id, $message );
            }
        } catch ( \Throwable $e ) {
            // Logging must not break the page.
        }
    }

    /**
     * Topics block for a post, or '' (none stored, malformed, nothing above the
     * threshold). Reads post meta and the cached taxonomy only.
     */
    private function topics_html( WP_Post $post, array $settings ): string {
        $raw = get_post_meta( $post->ID, '_ai4d_topics', true );
        if ( empty( $raw ) ) {
            return '';
        }
        $topics = json_decode( $raw, true );
        if ( ! is_array( $topics ) ) {
            return '';
        }
        return $this->build_html( $topics, $this->load_taxonomy(), $settings );
    }

    /**
     * Inline type: topics above the text, similar articles after it (priority 20,
     * after wpautop and shortcodes, so no markup rules are needed).
     */
    public function filter_content( $content ) {
        if ( ! is_string( $content ) ) {
            return $content;
        }
        $post = null;  // initialise so the catch block's $post->ID ?? 0 is safe even if try throws early
        try {
            $post = $GLOBALS['post'] ?? null;
            if ( ! $this->is_main_article( $post ) ) {
                return $content;
            }

            $settings = AI4D_Topics_Settings::get_all();

            if ( $post->post_type !== $settings['post_type'] ) {
                return $content;
            }

            // Topics always render above the article body so they sit just under
            // the title/byline (which most themes render outside the_content).
            return $this->topics_html( $post, $settings ) . $content . $this->build_similar_html( $post, $settings );

        } catch ( \Throwable $e ) {
            // Safety invariant: render-path never breaks the page.
            $this->log_render_error( (int) ( $post->ID ?? 0 ), 'renderer exception: ' . $e->getMessage() );
            return $content;
        }
    }

    /**
     * Background types (priority 9, before the OpenGov plugin's filter and
     * wpautop): topics . content . similar. Only the two fragments built here
     * are made single-line and bracket-safe; $content is returned as it came.
     */
    public function filter_content_background( $content ) {
        if ( ! is_string( $content ) ) {
            return $content;
        }
        $post = null;
        try {
            $post = $GLOBALS['post'] ?? null;
            if ( ! $this->is_main_article( $post ) ) {
                return $content;
            }

            $settings = AI4D_Topics_Settings::get_all();

            if ( $post->post_type === $settings['post_type']
                || ! in_array( $post->post_type, AI4D_Topics_Settings::processed_types( $settings ), true ) ) {
                return $content;
            }

            $before = self::shortcode_safe( $this->topics_html( $post, $settings ) );
            $after  = self::shortcode_safe( $this->build_similar_html( $post, $settings ) );
            return $before . $content . $after;

        } catch ( \Throwable $e ) {
            $this->log_render_error( (int) ( $post->ID ?? 0 ), 'renderer exception: ' . $e->getMessage() );
            return $content;
        }
    }

    /**
     * Keep a fragment of our own markup from being touched by later filters:
     * brackets become entities (no shortcode can run) and newlines go (no
     * wpautop line breaks).
     */
    public static function shortcode_safe( string $html ): string {
        return str_replace(
            array( '[', ']', "\r", "\n" ),
            array( '&#91;', '&#93;', '', '' ),
            $html
        );
    }

    /**
     * The "similar articles" block from stored suggestions (post meta only,
     * no HTTP), or ''. Never throws.
     */
    public function build_similar_html( WP_Post $post, array $settings ): string {
        try {
            // Without the consultation sent, the toolkit cannot leave out the
            // article's own consultation, so the block is not shown at all.
            if ( empty( $settings['similar_show'] ) || empty( $settings['send_groups'] ) ) {
                return '';
            }
            $stored = AI4D_Topics_Suggestions::get( $post->ID );
            if ( $stored === null || ! isset( $stored['threshold'] ) || $stored['threshold'] === null
                || ! is_array( $stored['items'] ?? null ) ) {
                return '';
            }

            $limit   = AI4D_Topics_Settings::similar_limit( $settings, 'other' );
            $current = (string) get_post_meta( $post->ID, '_ai4d_group', true );
            $items   = array();

            foreach ( $stored['items'] as $item ) {
                if ( count( $items ) >= $limit ) {
                    break;
                }
                if ( ! is_array( $item ) || ! isset( $item['id'] ) || ! is_numeric( $item['id'] ) ) {
                    continue;
                }
                $id    = (int) $item['id'];
                $other = get_post( $id );
                if ( self::similar_item_hidden( $other, $post->ID, $current, $settings ) ) {
                    continue;
                }
                $items[] = $this->similar_item_html( $other, $item['group'] ?? null );
            }

            if ( empty( $items ) ) {
                return '';
            }

            $header_text = (string) ( $settings['similar_header_text'] ?? '' );
            $header      = '';
            if ( $header_text !== '' ) {
                $disclosure = (string) ( $settings['display_ai_disclosure_text'] ?? '' );
                $header     = '<h3 class="ai4d-topics-header">' . esc_html( $header_text )
                    . ( $disclosure !== '' ? ' <span class="ai4d-topics-ai-disclosure">' . esc_html( $disclosure ) . '</span>' : '' )
                    . '</h3>';
            }

            return '<div class="ai4d-similar-block">' . $header
                 . '<ul class="ai4d-similar-list">' . implode( '', $items ) . '</ul></div>';
        } catch ( \Throwable $e ) {
            $this->log_render_error( (int) $post->ID, 'similar render exception: ' . $e->getMessage() );
            return '';
        }
    }

    /**
     * Whether the page would leave this suggestion out: the item is the current
     * article, or is gone, unpublished, password-protected, of an unprocessed
     * type, empty, a skip title, or now in the current article's consultation
     * (the toolkit's stored group can be stale; the live one decides).
     * Shared with the admin metabox. Never throws.
     *
     * @param WP_Post|null|mixed $other
     */
    public static function similar_item_hidden( $other, int $current_id, string $current_group, array $settings ): bool {
        try {
            if ( ! $other instanceof WP_Post || $other->ID === $current_id
                || $other->post_status !== 'publish'
                || post_password_required( $other )
                || $other->post_password !== ''
                || ! in_array( $other->post_type, AI4D_Topics_Settings::processed_types( $settings ), true )
                || AI4D_Topics_Extractor::article_text( $other ) === ''
                || AI4D_Topics_Settings::is_skip_title( (string) $other->post_title, $settings ) ) {
                return true;
            }
            return $current_group !== ''
                && (string) get_post_meta( $other->ID, '_ai4d_group', true ) === $current_group;
        } catch ( \Throwable $e ) {
            return true;
        }
    }

    private function similar_item_html( WP_Post $other, $group ): string {
        $html = '<li class="ai4d-similar-item"><a href="' . esc_url( get_permalink( $other ) ) . '">'
              . esc_html( get_the_title( $other ) ) . '</a>';

        if ( is_scalar( $group ) && (int) $group > 0 ) {
            $consultation = get_post( (int) $group );
            if ( $consultation instanceof WP_Post && $consultation->post_status === 'publish' ) {
                $html .= '<span class="ai4d-similar-consultation">Διαβούλευση: '
                       . esc_html( get_the_title( $consultation ) ) . '</span>';
            }
        }
        return $html . '</li>';
    }

    /**
     * Compact hierarchy: one line per parent, leaves listed inline after the
     * parent label separated by commas. Same grouping logic as render_hierarchy
     * but flattened into "Parent: leaf, leaf, leaf" — easier to skim than the
     * nested-list view.
     */
    private function render_compact( array $topics, array $taxonomy, string $header_html ): string {
        $parents = array();
        $leaves_by_parent = array();
        foreach ( $topics as $t ) {
            $kind = $t['kind'] ?? 'leaf';
            if ( $kind === 'parent' ) {
                $parents[ $t['slug'] ] = $t;
            } else {
                $parent_slug = $t['parent'] ?? '__orphan__';
                $leaves_by_parent[ $parent_slug ][] = $t;
            }
        }

        if ( empty( $parents ) ) {
            return '';
        }

        $blocks = array();
        foreach ( $parents as $slug => $parent ) {
            $parent_label = $this->resolve_label( $slug, $taxonomy );
            $leaf_labels = array();
            foreach ( $leaves_by_parent[ $slug ] ?? array() as $leaf ) {
                $leaf_labels[] = esc_html( $this->resolve_label( $leaf['slug'], $taxonomy, $leaf['label'] ?? null ) );
            }
            $leaves_html = $leaf_labels
                ? ': <span class="ai4d-topics-leaves">' . implode( ', ', $leaf_labels ) . '</span>'
                : '';
            $blocks[] = '<li class="ai4d-topics-parent"><strong>' . esc_html( $parent_label ) . '</strong>'
                        . $leaves_html
                        . '</li>';
        }

        return '<div class="ai4d-topics-block ai4d-topics-compact">' . $header_html
             . '<ul class="ai4d-topics-list">' . implode( '', $blocks ) . '</ul></div>';
    }

    private function render_hierarchy( array $topics, array $taxonomy, string $header_html ): string {
        $parents = array();
        $leaves_by_parent = array();
        foreach ( $topics as $t ) {
            $kind = $t['kind'] ?? 'leaf';
            if ( $kind === 'parent' ) {
                $parents[ $t['slug'] ] = $t;
            } else {
                // Note: leaves with no matching parent get bucketed under '__orphan__' but
                // are never rendered (the outer loop walks $parents only). The backend's
                // current contract always emits both a parent and leaf record together,
                // so this is correct for v1. If that changes, render orphans separately.
                $parent_slug = $t['parent'] ?? '__orphan__';
                $leaves_by_parent[ $parent_slug ][] = $t;
            }
        }

        if ( empty( $parents ) ) {
            return '';
        }

        $blocks = array();
        foreach ( $parents as $slug => $parent ) {
            // Parent labels live in the taxonomy transient (no stored label here —
            // synthesized parents have label=null). Leaf labels are stored directly
            // by api-client from the extract response, so they render immediately.
            $parent_label = $this->resolve_label( $slug, $taxonomy );
            $leaf_items = array();
            foreach ( $leaves_by_parent[ $slug ] ?? array() as $leaf ) {
                $leaf_label = $this->resolve_label( $leaf['slug'], $taxonomy, $leaf['label'] ?? null );
                $leaf_items[] = '<li>' . esc_html( $leaf_label ) . '</li>';
            }
            $blocks[] = '<li class="ai4d-topics-parent"><strong>' . esc_html( $parent_label ) . '</strong>'
                        . ( $leaf_items ? '<ul>' . implode( '', $leaf_items ) . '</ul>' : '' )
                        . '</li>';
        }

        return '<div class="ai4d-topics-block ai4d-topics-hierarchy">' . $header_html
             . '<ul class="ai4d-topics-list">' . implode( '', $blocks ) . '</ul></div>';
    }
}
