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
     * Static so similar_sections() can use it; $this-> calls still work.
     */
    public static function log_render_error( int $post_id, string $message ): void {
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
     * no HTTP), or ''. With the same-consultation switch off: one heading and
     * list, as in 0.2.x. With it on: a section per shown list, same first.
     * Never throws.
     */
    public function build_similar_html( WP_Post $post, array $settings ): string {
        try {
            // Without the consultation sent, the toolkit cannot leave out the
            // article's own consultation, so the block is not shown at all.
            if ( empty( $settings['similar_show'] ) || empty( $settings['send_groups'] ) ) {
                return '';
            }
            $sections = self::similar_sections( $post, $settings );
            $other    = $sections['other'];

            if ( ! $sections['two'] ) {
                if ( $other === null || ! $other['shown'] ) {
                    return '';
                }
                return '<div class="ai4d-similar-block">'
                     . $this->similar_header_html( (string) ( $settings['similar_header_text'] ?? '' ), $settings )
                     . $this->similar_list_html( $other['rows'], true ) . '</div>';
            }

            $html = '';
            $same = $sections['same'];
            if ( $same !== null && $same['shown'] ) {
                $html .= '<section class="ai4d-similar-section ai4d-similar-same">'
                       . $this->similar_header_html( (string) ( $settings['similar_same_header_text'] ?? '' ), $settings )
                       . $this->similar_list_html( $same['rows'], false ) . '</section>';
            }
            if ( $other !== null && $other['shown'] ) {
                $html .= '<section class="ai4d-similar-section ai4d-similar-other">'
                       . $this->similar_header_html( (string) ( $settings['similar_header_text'] ?? '' ), $settings )
                       . $this->similar_list_html( $other['rows'], true ) . '</section>';
            }
            return $html === '' ? '' : '<div class="ai4d-similar-block">' . $html . '</div>';
        } catch ( \Throwable $e ) {
            $this->log_render_error( (int) $post->ID, 'similar render exception: ' . $e->getMessage() );
            return '';
        }
    }

    /**
     * Both similar-articles sections as the page would show them, from post
     * meta only. Ignores similar_show and send_groups ('shown' means "would be
     * shown if the block were on"); the page checks those first, the admin
     * metabox calls this whatever they are. With $all false a section stops
     * once its cap is filled; with $all true every row is evaluated and rows
     * past the cap get 'over_count'. In a section with a note, rows that passed
     * their filters have reason null but shown false: grey on shown, never on reason.
     * Never throws (both sections null then).
     *
     * @return array{two: bool, same: ?array, other: ?array}
     */
    public static function similar_sections( WP_Post $post, array $settings, bool $all = false ): array {
        $result = array( 'two' => ! empty( $settings['similar_same_show'] ), 'same' => null, 'other' => null );
        try {
            $stored = AI4D_Topics_Suggestions::get( $post->ID );
            if ( $stored === null ) {
                return $result;
            }
            $current  = (string) get_post_meta( $post->ID, '_ai4d_group', true );
            $standard = ! empty( $stored['source_standard_clause'] );

            $same_ids = array();
            if ( is_array( $stored['same'] ?? null ) ) {
                $same      = $stored['same'];
                $threshold = self::similar_threshold( $same );
                $note      = null;
                if ( ! $result['two'] ) {
                    $note = 'switch_off';
                } elseif ( $standard ) {
                    $note = 'standard_clause';
                } elseif ( $threshold === null ) {
                    $note = 'no_threshold';
                } elseif ( $current === '' || ! is_scalar( $same['group'] ?? null ) || (string) $same['group'] !== $current ) {
                    $note = 'group_changed';
                }
                $neighbours = array_map( 'intval', array_filter( (array) ( $same['neighbours'] ?? array() ), 'is_numeric' ) );

                $rows = self::similar_rows(
                    $same['items'] ?? null,
                    AI4D_Topics_Settings::similar_limit( $settings, 'same' ),
                    $note === null || $all,
                    $all,
                    function ( $item, $other ) use ( $post, $current, $settings, $neighbours ) {
                        if ( self::similar_item_hidden( $other, $post->ID, $current, $settings, true )
                            || (string) get_post_meta( $other->ID, '_ai4d_group', true ) !== $current ) {
                            return 'hidden';
                        }
                        return in_array( $other->ID, $neighbours, true ) ? 'neighbour' : null;
                    }
                );
                $result['same'] = self::similar_section( $rows, $note, $threshold );
                if ( $result['same']['shown'] ) {
                    foreach ( $result['same']['rows'] as $row ) {
                        if ( $row['shown'] ) {
                            $same_ids[] = $row['post']->ID;
                        }
                    }
                }
            }

            $threshold = self::similar_threshold( $stored );
            $note      = $standard ? 'standard_clause' : ( $threshold === null ? 'no_threshold' : null );
            $groups    = array();
            $rows      = self::similar_rows(
                $stored['items'] ?? null,
                AI4D_Topics_Settings::similar_limit( $settings, 'other' ),
                $note === null || $all,
                $all,
                function ( $item, $other ) use ( $post, $current, $settings, $same_ids, &$groups ) {
                    // Checked first: a same item's live group is the current
                    // one, so similar_item_hidden() would call it 'hidden'.
                    if ( in_array( $other->ID, $same_ids, true ) ) {
                        return 'duplicate';
                    }
                    if ( self::similar_item_hidden( $other, $post->ID, $current, $settings ) ) {
                        return 'hidden';
                    }
                    if ( AI4D_Topics_Settings::has_excluded_prefix( (string) $other->post_title, $settings ) ) {
                        return 'prefix';
                    }
                    $group = $item['group'] ?? null;
                    if ( is_scalar( $group ) && isset( $groups[ (string) $group ] ) ) {
                        return 'per_consultation';
                    }
                    return null;
                },
                function ( $item ) use ( &$groups ) {
                    // One per consultation: only a shown item claims its group.
                    $group = $item['group'] ?? null;
                    if ( is_scalar( $group ) && (string) $group !== '' ) {
                        $groups[ (string) $group ] = true;
                    }
                }
            );
            $result['other'] = self::similar_section( $rows, $note, $threshold );
            return $result;
        } catch ( \Throwable $e ) {
            self::log_render_error( (int) $post->ID, 'similar sections exception: ' . $e->getMessage() );
            return array( 'two' => $result['two'], 'same' => null, 'other' => null );
        }
    }

    /** A stored threshold as a float, or null when missing or not a number. */
    private static function similar_threshold( array $part ): ?float {
        $t = $part['threshold'] ?? null;
        return is_numeric( $t ) ? (float) $t : null;
    }

    /**
     * Rows for one section, in stored order. $filter( $item, WP_Post ) returns a
     * reason or null; an item without a usable ID, or whose post is gone, is
     * 'hidden'. $on_shown( $item ) runs for each shown row. Rows past the cap:
     * not evaluated ($all false), or 'over_count' when no filter applies.
     * $evaluate false (a noted section on the page) returns no rows.
     */
    private static function similar_rows( $items, int $limit, bool $evaluate, bool $all, callable $filter, ?callable $on_shown = null ): array {
        $rows = array();
        if ( ! $evaluate || ! is_array( $items ) ) {
            return $rows;
        }
        $shown = 0;
        foreach ( $items as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            if ( ! $all && $shown >= $limit ) {
                break;
            }
            $id     = isset( $item['id'] ) && is_numeric( $item['id'] ) ? (int) $item['id'] : 0;
            $other  = $id > 0 ? get_post( $id ) : null;
            $other  = $other instanceof WP_Post ? $other : null;
            $reason = $other === null ? 'hidden' : $filter( $item, $other );
            if ( $reason === null && $shown >= $limit ) {
                $reason = 'over_count';
            }
            if ( $reason === null ) {
                $shown++;
                if ( $on_shown !== null ) {
                    $on_shown( $item );
                }
            }
            $rows[] = array( 'item' => $item, 'post' => $other, 'reason' => $reason, 'shown' => $reason === null );
        }
        return $rows;
    }

    /** A section from its rows: shown when it has no note and a shown row. */
    private static function similar_section( array $rows, ?string $note, ?float $threshold ): array {
        $any = false;
        foreach ( $rows as $i => $row ) {
            if ( $note !== null ) {
                $rows[ $i ]['shown'] = false;
            } elseif ( $row['shown'] ) {
                $any = true;
            }
        }
        return array( 'shown' => $note === null && $any, 'note' => $note, 'threshold' => $threshold, 'rows' => $rows );
    }

    /** A similar-articles heading with the AI disclosure; '' for empty text. */
    private function similar_header_html( string $header_text, array $settings ): string {
        if ( $header_text === '' ) {
            return '';
        }
        $disclosure = (string) ( $settings['display_ai_disclosure_text'] ?? '' );
        return '<h3 class="ai4d-topics-header">' . esc_html( $header_text )
            . ( $disclosure !== '' ? ' <span class="ai4d-topics-ai-disclosure">' . esc_html( $disclosure ) . '</span>' : '' )
            . '</h3>';
    }

    /** The list of a section's shown rows. */
    private function similar_list_html( array $rows, bool $with_consultation ): string {
        $items = '';
        foreach ( $rows as $row ) {
            if ( $row['shown'] ) {
                $items .= $this->similar_item_html( $row['post'], $with_consultation ? ( $row['item']['group'] ?? null ) : null );
            }
        }
        return '<ul class="ai4d-similar-list">' . $items . '</ul>';
    }

    /**
     * Whether the page would leave this suggestion out: the item is the current
     * article, or is gone, unpublished, password-protected, of an unprocessed
     * type, empty, a skip title, or now in the current article's consultation
     * (the toolkit's stored group can be stale; the live one decides). The
     * same-consultation section passes $allow_same_group true to keep that last
     * rule off. Shared with the admin metabox. Never throws.
     *
     * @param WP_Post|null|mixed $other
     */
    public static function similar_item_hidden( $other, int $current_id, string $current_group, array $settings, bool $allow_same_group = false ): bool {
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
            return ! $allow_same_group
                && $current_group !== ''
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
