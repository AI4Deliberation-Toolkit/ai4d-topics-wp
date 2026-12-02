<?php
/**
 * Admin UX — settings page, metabox + re-extract button, posts-list column, log viewer.
 *
 * Per spec § Admin UX.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AI4D_Topics_Admin {

    const SETTINGS_SLUG = 'ai4d-topics-settings';
    const LOG_VIEWER_SLUG = 'ai4d-topics-log';
    const NONCE_RE_EXTRACT = 'ai4d_topics_reextract';
    const NONCE_CLEAR = 'ai4d_topics_clear';

    private $extractor;
    private $suggestions;
    private $scan = null;

    public function __construct( ?AI4D_Topics_Extractor $extractor = null, ?AI4D_Topics_Suggestions $suggestions = null ) {
        $this->extractor   = $extractor ?: new AI4D_Topics_Extractor();
        $this->suggestions = $suggestions;
    }

    /** Built on first use, with its own client of the same connection. */
    private function suggestions(): AI4D_Topics_Suggestions {
        if ( $this->suggestions === null ) {
            $this->suggestions = new AI4D_Topics_Suggestions( null, $this->extractor );
        }
        return $this->suggestions;
    }

    /**
     * Metabox and column hooks for the processed types, added on admin_init so
     * post types registered on init (OpenGov's) are covered (decision 24).
     */
    public function register_admin_init_hooks(): void {
        add_action( 'admin_init', array( $this, 'register_metabox_for_current_screen' ) );
        add_action( 'admin_init', array( $this, 'register_columns_for_processed_types' ) );
    }

    public function register_columns_for_processed_types(): void {
        try {
            foreach ( AI4D_Topics_Settings::processed_types() as $type ) {
                add_filter( 'manage_' . $type . '_posts_columns', array( $this, 'register_column' ) );
                add_action( 'manage_' . $type . '_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
            }
        } catch ( \Throwable $e ) {
            AI4D_Topics_Log::append( 'admin_error', 0, 'admin hook error in ' . __FUNCTION__ . ': ' . $e->getMessage() );
        }
    }

    public function register_settings_page(): void {
        add_options_page(
            'AI4D Topics',
            'AI4D Topics',
            'manage_options',
            self::SETTINGS_SLUG,
            array( $this, 'render_settings_page' )
        );

        register_setting( 'ai4d_topics_settings_group', 'ai4d_topics_settings', array(
            'sanitize_callback' => array( 'AI4D_Topics_Settings', 'sanitize' ),
        ) );
    }

    public function render_settings_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Insufficient permissions' );
        }
        try {
            $this->scan = null;
            $settings = AI4D_Topics_Settings::get_all();
            ?>
            <div class="wrap">
                <h1>AI4D Topics — Settings</h1>
                <form method="post" action="options.php">
                    <?php settings_fields( 'ai4d_topics_settings_group' ); ?>

                    <h2>Backend</h2>
                    <?php $connection = AI4D_Topics_Settings::connection(); ?>
                    <?php if ( $connection['mode'] === 'gateway' && $connection['error'] === 'gateway_not_configured' ): ?>
                        <div class="notice notice-warning inline">
                            <p>Via the gateway is selected but the gateway URL or key is empty: extraction is skipped
                            (<code>gateway_not_configured</code>) until both are set. Select Direct to go back.</p>
                        </div>
                    <?php endif; ?>
                    <table class="form-table">
                        <tr>
                            <th><label>Connection mode</label></th>
                            <td>
                                <?php foreach ( array( 'direct' => 'Direct to the toolkit', 'gateway' => 'Via the AI4D gateway' ) as $mode => $mode_label ): ?>
                                    <label>
                                        <input type="radio" name="ai4d_topics_settings[connection_mode]"
                                               value="<?php echo esc_attr( $mode ); ?>"
                                            <?php checked( $connection['mode'], $mode ); ?> />
                                        <?php echo esc_html( $mode_label ); ?>
                                    </label><br>
                                <?php endforeach; ?>
                                <p class="description">Both groups below are kept whichever mode is selected; switching applies from the next call.</p>
                            </td>
                        </tr>
                    </table>

                    <h3>Direct</h3>
                    <table class="form-table">
                        <tr>
                            <th><label for="backend_url">Toolkit URL</label></th>
                            <td>
                                <input name="ai4d_topics_settings[backend_url]" id="backend_url" type="url"
                                       value="<?php echo esc_attr( $settings['backend_url'] ); ?>" class="regular-text" />
                                <p class="description">Full base URL of the topic toolkit, no path, e.g. https://api.example.com</p>
                            </td>
                        </tr>
                        <?php $this->render_key_row( 'toolkit_key', 'Toolkit key', $settings, '(optional; the toolkit has no key yet)' ); ?>
                    </table>

                    <h3>Via the gateway</h3>
                    <table class="form-table">
                        <tr>
                            <th><label for="gateway_url">Gateway URL</label></th>
                            <td>
                                <input name="ai4d_topics_settings[gateway_url]" id="gateway_url" type="url"
                                       value="<?php echo esc_attr( $settings['gateway_url'] ); ?>" class="regular-text" />
                                <p class="description">Full base URL of the AI4D gateway, no path, e.g. https://gw.example.com (not …/api/v1)</p>
                            </td>
                        </tr>
                        <?php $this->render_key_row( 'gateway_key', 'Gateway key', $settings, 'The platform key issued by the gateway.' ); ?>
                    </table>

                    <h2>What to process</h2>
                    <table class="form-table">
                        <tr>
                            <th><label for="post_type">Post type</label></th>
                            <td><input name="ai4d_topics_settings[post_type]" id="post_type"
                                       value="<?php echo esc_attr( $settings['post_type'] ); ?>" /></td>
                        </tr>
                        <tr>
                            <th><label for="include_tag">Include tag</label></th>
                            <td>
                                <input name="ai4d_topics_settings[include_tag]" id="include_tag"
                                       value="<?php echo esc_attr( $settings['include_tag'] ); ?>" />
                                <p class="description">Empty = process all non-excluded posts.</p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="exclude_tags">Exclude tags</label></th>
                            <td>
                                <input name="ai4d_topics_settings[exclude_tags]" id="exclude_tags" class="regular-text"
                                       value="<?php echo esc_attr( implode( ', ', $settings['exclude_tags'] ) ); ?>" />
                                <p class="description">Comma-separated list (e.g. "deliberation, draft-only").</p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="dry_run">Dry-run mode</label></th>
                            <td>
                                <input type="checkbox" name="ai4d_topics_settings[dry_run]" id="dry_run" value="1"
                                    <?php checked( $settings['dry_run'] ); ?> />
                                <span class="description">Log what would happen but skip backend calls and meta writes.</span>
                            </td>
                        </tr>
                    </table>

                    <h2>Consultations and similar articles</h2>
                    <?php $this->render_consultation_notices( $settings ); ?>
                    <table class="form-table">
                        <tr>
                            <th><label for="send_groups">Send consultation</label></th>
                            <td>
                                <input type="checkbox" name="ai4d_topics_settings[send_groups]" id="send_groups" value="1"
                                    <?php checked( $settings['send_groups'] ); ?> />
                                <span class="description">Send the consultation each article belongs to, so suggestions can skip its own consultation.</span>
                                <?php $this->render_eligible_note(); ?>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="send_titles">Send titles</label></th>
                            <td>
                                <input type="checkbox" name="ai4d_topics_settings[send_titles]" id="send_titles" value="1"
                                    <?php checked( $settings['send_titles'] ); ?> />
                                <span class="description">Switch on only after the toolkit profile is rebuilt from title and body.</span>
                                <?php $this->render_eligible_note(); ?>
                            </td>
                        </tr>
                        <tr>
                            <th><label>Background post types</label></th>
                            <td>
                                <?php foreach ( $this->background_type_choices( $settings ) as $type => $type_label ): ?>
                                    <label>
                                        <input type="checkbox" name="ai4d_topics_settings[background_post_types][]"
                                               value="<?php echo esc_attr( $type ); ?>"
                                            <?php checked( in_array( $type, (array) $settings['background_post_types'], true ) ); ?> />
                                        <?php echo esc_html( $type_label ); ?> <code><?php echo esc_html( $type ); ?></code>
                                    </label><br>
                                <?php endforeach; ?>
                                <?php foreach ( $this->unregistered_background_types( $settings ) as $type ): ?>
                                    <label>
                                        <input type="checkbox" name="ai4d_topics_settings[background_post_types][]"
                                               value="<?php echo esc_attr( $type ); ?>" checked='checked' />
                                        <code><?php echo esc_html( $type ); ?></code> <em>(not registered right now; kept)</em>
                                    </label><br>
                                <?php endforeach; ?>
                                <p class="description">Processed only by the background runner, never on save (e.g. OpenGov articles).</p>
                                <?php $this->render_eligible_note(); ?>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="consultation_tag">Consultation tag</label></th>
                            <td>
                                <input name="ai4d_topics_settings[consultation_tag]" id="consultation_tag"
                                       value="<?php echo esc_attr( $settings['consultation_tag'] ); ?>" />
                                <p class="description">Tag slug marking posts that are consultations; their Query Loop defines their articles.</p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="consultation_parent_page">Consultation parent page</label></th>
                            <td>
                                <?php $this->render_parent_page_row( $settings ); ?>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="skip_titles">Skip titles</label></th>
                            <td>
                                <textarea name="ai4d_topics_settings[skip_titles]" id="skip_titles" rows="4" class="large-text"><?php echo esc_textarea( implode( "\n", (array) $settings['skip_titles'] ) ); ?></textarea>
                                <p class="description">One title per line. Articles with these titles are never sent and never suggested
                                (case, accents and spacing are ignored).</p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="similar_show">Show similar articles</label></th>
                            <td>
                                <input type="checkbox" name="ai4d_topics_settings[similar_show]" id="similar_show" value="1"
                                    <?php checked( $settings['similar_show'] ); ?> />
                                <span class="description">Show a block of similar articles under each article.</span>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="similar_same_show">Include articles from the same consultation</label></th>
                            <td>
                                <input type="checkbox" name="ai4d_topics_settings[similar_same_show]" id="similar_same_show" value="1"
                                    <?php checked( $settings['similar_same_show'] ); ?> />
                            </td>
                        </tr>
                        <tr>
                            <th><label for="similar_same_count">Items from the same consultation</label></th>
                            <td><input type="number" min="1" max="5" name="ai4d_topics_settings[similar_same_count]" id="similar_same_count" placeholder="2"
                                       value="<?php echo esc_attr( $settings['similar_same_count'] ); ?>" /></td>
                        </tr>
                        <tr>
                            <th><label for="similar_same_header_text">Same-consultation heading</label></th>
                            <td><input name="ai4d_topics_settings[similar_same_header_text]" id="similar_same_header_text" class="regular-text"
                                       value="<?php echo esc_attr( $settings['similar_same_header_text'] ); ?>" /></td>
                        </tr>
                        <tr>
                            <th><label for="similar_same_min_percentile">Minimum percentile (same consultation)</label></th>
                            <td>
                                <select name="ai4d_topics_settings[similar_same_min_percentile]" id="similar_same_min_percentile">
                                    <option value="" <?php selected( (string) $settings['similar_same_min_percentile'], '' ); ?>>Toolkit default</option>
                                    <?php foreach ( AI4D_Topics_Settings::SIMILAR_PERCENTILES as $percentile ): ?>
                                        <option value="<?php echo esc_attr( $percentile ); ?>"
                                            <?php selected( (string) $settings['similar_same_min_percentile'], $percentile ); ?>><?php echo esc_html( $percentile ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description">For tuning only: how similar an article must be to be suggested.</p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="similar_count">Items from other consultations</label></th>
                            <td><input type="number" min="1" max="5" name="ai4d_topics_settings[similar_count]" id="similar_count" placeholder="3"
                                       value="<?php echo esc_attr( $settings['similar_count'] ); ?>" /></td>
                        </tr>
                        <tr>
                            <th><label for="similar_header_text">Other-consultations heading</label></th>
                            <td><input name="ai4d_topics_settings[similar_header_text]" id="similar_header_text" class="regular-text"
                                       value="<?php echo esc_attr( $settings['similar_header_text'] ); ?>" /></td>
                        </tr>
                        <tr>
                            <th><label for="similar_min_percentile">Minimum percentile (other consultations)</label></th>
                            <td>
                                <select name="ai4d_topics_settings[similar_min_percentile]" id="similar_min_percentile">
                                    <option value="" <?php selected( (string) $settings['similar_min_percentile'], '' ); ?>>Toolkit default</option>
                                    <?php foreach ( AI4D_Topics_Settings::SIMILAR_PERCENTILES as $percentile ): ?>
                                        <option value="<?php echo esc_attr( $percentile ); ?>"
                                            <?php selected( (string) $settings['similar_min_percentile'], $percentile ); ?>><?php echo esc_html( $percentile ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description">For tuning only: how similar an article must be to be suggested.</p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="similar_exclude_prefixes">Never suggest from other consultations: titles starting with</label></th>
                            <td>
                                <textarea name="ai4d_topics_settings[similar_exclude_prefixes]" id="similar_exclude_prefixes" rows="3" class="large-text"><?php echo esc_textarea( implode( "\n", (array) $settings['similar_exclude_prefixes'] ) ); ?></textarea>
                                <p class="description">One per line, e.g. ΜΕΡΟΣ. Case and accents are ignored. Applies to other consultations only.</p>
                            </td>
                        </tr>
                    </table>

                    <h2>Display</h2>
                    <table class="form-table">
                        <tr>
                            <th><label>Shape</label></th>
                            <td>
                                <?php foreach ( AI4D_Topics_Settings::ALLOWED_SHAPES as $shape ): ?>
                                    <label>
                                        <input type="radio" name="ai4d_topics_settings[display_shape]"
                                               value="<?php echo esc_attr( $shape ); ?>"
                                            <?php checked( $settings['display_shape'], $shape ); ?> />
                                        <?php echo esc_html( $shape ); ?>
                                    </label><br>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="display_top_n">Top N (chips only)</label></th>
                            <td><input type="number" min="1" max="20" name="ai4d_topics_settings[display_top_n]" id="display_top_n"
                                       value="<?php echo esc_attr( $settings['display_top_n'] ); ?>" /></td>
                        </tr>
                        <tr>
                            <th><label for="display_min_score">Minimum score</label></th>
                            <td>
                                <input type="number" step="0.1" min="0" max="10" name="ai4d_topics_settings[display_min_score]"
                                       id="display_min_score" value="<?php echo esc_attr( $settings['display_min_score'] ); ?>" />
                                <p class="description">Topics scoring below this value are hidden on the public page.
                                The admin metabox shows all topics with below-threshold ones greyed out so you can tune the cutoff.
                                Default <code>2.0</code>; typical relevant topics score 2.0–4.0.</p>
                            </td>
                        </tr>
                        <tr>
                            <th><label>Show header</label></th>
                            <td>
                                <input type="checkbox" name="ai4d_topics_settings[display_show_header]" value="1"
                                    <?php checked( $settings['display_show_header'] ); ?> />
                            </td>
                        </tr>
                        <tr>
                            <th><label for="display_header_text">Header text</label></th>
                            <td><input name="ai4d_topics_settings[display_header_text]" id="display_header_text" class="regular-text"
                                       value="<?php echo esc_attr( $settings['display_header_text'] ); ?>" /></td>
                        </tr>
                        <tr>
                            <th><label for="display_ai_disclosure_text">AI disclosure</label></th>
                            <td>
                                <input name="ai4d_topics_settings[display_ai_disclosure_text]" id="display_ai_disclosure_text" class="regular-text"
                                       value="<?php echo esc_attr( $settings['display_ai_disclosure_text'] ); ?>" />
                                <p class="description">Shown as a small note next to the header, e.g. "AI-generated".
                                Leave empty to hide. Customize for your audience's language.</p>
                            </td>
                        </tr>
                    </table>

                    <h2>Lifecycle</h2>
                    <table class="form-table">
                        <tr>
                            <th><label>On uninstall</label></th>
                            <td>
                                <?php foreach ( AI4D_Topics_Settings::ALLOWED_UNINSTALL as $opt ): ?>
                                    <label>
                                        <input type="radio" name="ai4d_topics_settings[uninstall_behavior]"
                                               value="<?php echo esc_attr( $opt ); ?>"
                                            <?php checked( $settings['uninstall_behavior'], $opt ); ?> />
                                        <?php echo esc_html( $opt ); ?>
                                    </label><br>
                                <?php endforeach; ?>
                            </td>
                        </tr>
                    </table>

                    <?php submit_button(); ?>
                </form>
            </div>
            <?php
        } catch ( \Throwable $e ) {
            AI4D_Topics_Log::append( 'admin_error', 0, 'admin render error in ' . __FUNCTION__ . ': ' . $e->getMessage() );
            echo '<p style="color:#a00"><strong>AI4D Topics:</strong> error rendering this section — see Tools → AI4D Topics Log.</p>';
        }
    }

    /** Registered public post types a site can hand to the runner (not the inline type). */
    private function background_type_choices( array $settings ): array {
        $out = array();
        foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type => $obj ) {
            if ( $type === (string) $settings['post_type'] || $type === 'attachment' ) {
                continue;
            }
            $out[ $type ] = (string) ( $obj->labels->name ?? $type );
        }
        return $out;
    }

    /** Stored background types whose post type is not registered right now. */
    private function unregistered_background_types( array $settings ): array {
        $out = array();
        foreach ( (array) $settings['background_post_types'] as $type ) {
            if ( is_string( $type ) && $type !== '' && ! post_type_exists( $type ) ) {
                $out[] = $type;
            }
        }
        return $out;
    }

    /** One runner scan per settings-page render, shared by all notes. */
    private function scan(): array {
        if ( $this->scan === null ) {
            $this->scan = ( new AI4D_Topics_Runner( $this->extractor ) )->scan();
        }
        return $this->scan;
    }

    /**
     * The parent page select. The stored page is always an option, whatever its
     * state, so saving other settings never resets it (and it renders while pages
     * are processed too, for the same reason).
     */
    private function render_parent_page_row( array $settings ): void {
        $stored = max( 0, (int) ( $settings['consultation_parent_page'] ?? 0 ) );
        $name   = 'ai4d_topics_settings[consultation_parent_page]';
        $select = wp_dropdown_pages( array(
            'name'              => $name,
            'id'                => 'consultation_parent_page',
            'selected'          => $stored,
            'show_option_none'  => '— None —',
            'option_none_value' => '0',
            'post_status'       => 'publish',
            'echo'              => 0,
        ) );
        if ( ! is_string( $select ) || $select === '' ) {
            $select = '<select name="' . esc_attr( $name ) . '" id="consultation_parent_page">'
                . '<option value="0">' . esc_html( '— None —' ) . '</option></select>';
        }
        if ( $stored > 0 && ! preg_match( '/value=[\'"]' . $stored . '[\'"]/', $select ) ) {
            $page = get_post( $stored );
            if ( ! ( $page instanceof WP_Post ) || $page->post_type !== 'page' ) {
                $label = '#' . $stored . ' (missing)';
            } else {
                $label = get_the_title( $page ) . ( $page->post_status === 'publish' ? '' : ' (not published)' );
            }
            $option = '<option value="' . (int) $stored . '" selected="selected">' . esc_html( $label ) . '</option>';
            $pos    = strripos( $select, '</select>' );
            $select = $pos === false ? $select . $option : substr_replace( $select, $option, $pos, 0 );
        }
        echo $select; // phpcs:ignore WordPress.Security.EscapeOutput -- built from wp_dropdown_pages() and escaped parts.
        ?>
        <p class="description">Published pages directly under this page are consultations, in addition to posts with the consultation tag. Their articles are read from the page's Query Loop.</p>
        <?php if ( in_array( 'page', AI4D_Topics_Settings::processed_types( $settings ), true ) ) : ?>
            <p class="description">Not available while pages are processed as articles.</p>
        <?php endif;
    }

    /** The number of eligible articles, by the runner's own scan. Counts pass check_connection false (decision 22). */
    private function render_eligible_note(): void {
        try {
            $scan = $this->scan();
            echo '<p class="description">Currently ' . (int) $scan['eligible'] . ' eligible article'
                . ( (int) $scan['eligible'] === 1 ? '' : 's' )
                . '. Changing this setting re-sends them in the background.</p>';
        } catch ( \Throwable $e ) {
            AI4D_Topics_Log::append( 'admin_error', 0, 'admin render error in ' . __FUNCTION__ . ': ' . $e->getMessage() );
        }
    }

    /** After a save: how many articles are now out of date (those due now plus those waiting on a retry). */
    private function render_consultation_notices( array $settings ): void {
        if ( empty( $_GET['settings-updated'] ) || ! AI4D_Topics_Settings::runner_active( $settings ) ) {
            return;
        }
        try {
            $scan = $this->scan();
            $n    = count( $scan['out_of_date'] ) + count( $scan['retry_waiting'] );
            if ( $n > 0 ) {
                echo '<div class="notice notice-info inline"><p>'
                    . (int) $n . ( $n === 1 ? ' article is' : ' articles are' )
                    . ' out of date and will be re-sent in the background.</p></div>';
            }
        } catch ( \Throwable $e ) {
            AI4D_Topics_Log::append( 'admin_error', 0, 'admin render error in ' . __FUNCTION__ . ': ' . $e->getMessage() );
        }
    }

    /**
     * A write-only key field: never prints the stored key. The input renders
     * empty (and autocomplete="new-password" keeps the browser from filling in
     * the admin's WP password); an empty save keeps the stored key, and the
     * clear box removes it (see AI4D_Topics_Settings::sanitize()).
     */
    private function render_key_row( string $field, string $label, array $settings, string $description ): void {
        $status = $settings[ $field ] !== '' ? 'set — leave empty to keep' : 'not set';
        ?>
        <tr>
            <th><label for="<?php echo esc_attr( $field ); ?>"><?php echo esc_html( $label ); ?></label></th>
            <td>
                <input type="password" name="ai4d_topics_settings[<?php echo esc_attr( $field ); ?>]" id="<?php echo esc_attr( $field ); ?>"
                       value="" autocomplete="new-password" class="regular-text" />
                <span class="ai4d-key-status"><?php echo esc_html( $status ); ?></span>
                <br>
                <label>
                    <input type="checkbox" name="ai4d_topics_settings[<?php echo esc_attr( $field ); ?>_clear]" value="1" />
                    Clear stored key
                </label>
                <p class="description"><?php echo esc_html( $description ); ?></p>
            </td>
        </tr>
        <?php
    }

    /** @param WP_Post|null $post The post being edited (add_meta_boxes_{type} passes it); default: the inline type. */
    public function register_metabox( $post = null ): void {
        $post_type = $post instanceof WP_Post ? $post->post_type : AI4D_Topics_Settings::get( 'post_type' );
        add_meta_box(
            'ai4d-topics-metabox',
            'AI4D Topics',
            array( $this, 'render_metabox' ),
            $post_type,
            'side',
            'default'
        );
    }

    public function render_metabox( WP_Post $post ): void {
        try {
            $raw_topics   = get_post_meta( $post->ID, '_ai4d_topics', true );
            $extracted_at = get_post_meta( $post->ID, '_ai4d_extracted_at', true );
            $tax_version  = get_post_meta( $post->ID, '_ai4d_taxonomy_version', true );
            $error        = get_post_meta( $post->ID, '_ai4d_extraction_error', true );

            // Read taxonomy from cache only — don't trigger a network call inline with
            // the edit-screen render. Falls back to slug-as-label if no cache (acceptable
            // for admin-only context).
            $renderer = new AI4D_Topics_Renderer();
            $cached   = get_transient( AI4D_Topics_Renderer::TRANSIENT_KEY );
            $taxonomy = ( is_array( $cached ) && isset( $cached['payload'] ) )
                ? $cached['payload']
                : array( 'topics' => array() );

            if ( $error ) {
                // 'skipped: <reason>' indicates the eligibility gate rejected the post
                // (e.g., backend URL not set, wrong post type, excluded tag). Distinct
                // from a real failure where the API was called and returned non-2xx.
                if ( strpos( $error, 'skipped: ' ) === 0 ) {
                    $reason = substr( $error, strlen( 'skipped: ' ) );
                    echo '<p style="color:#a00"><strong>Last extraction skipped:</strong> ' . esc_html( $reason ) . '</p>';
                } else {
                    echo '<p style="color:#a00"><strong>Last extraction failed:</strong> ' . esc_html( $error ) . '</p>';
                }
            }

            if ( ! $raw_topics ) {
                echo '<p>No extraction yet.</p>';
            } else {
                $topics = json_decode( $raw_topics, true );
                if ( is_array( $topics ) ) {
                    echo '<p><strong>Last extracted:</strong> ' . esc_html( date_i18n( 'Y-m-d H:i', (int) $extracted_at ) ) . '</p>';
                    if ( $tax_version ) {
                        echo '<p><strong>Taxonomy version:</strong> ' . esc_html( $tax_version ) . '</p>';
                    }
                    $settings_all = AI4D_Topics_Settings::get_all();
                    $min_score    = (float) $settings_all['display_min_score'];
                    echo '<ul style="margin-left:1em">';
                    foreach ( $topics as $t ) {
                        $label  = $renderer->resolve_label( $t['slug'], $taxonomy, $t['label'] ?? null );
                        $score  = (float) ( $t['score'] ?? 0 );
                        $hidden = $score < $min_score;
                        // Below-threshold topics: greyed out + suffix tag. Admin still
                        // sees what was extracted (useful for tuning the cutoff).
                        $style  = $hidden ? ' style="color:#888"' : '';
                        $suffix = $hidden ? ' <em style="color:#888">(below threshold)</em>' : '';
                        echo '<li' . $style . '>' . esc_html( $label )
                             . ' <small>(' . esc_html( number_format( $score, 2 ) ) . ')</small>'
                             . $suffix . '</li>';
                    }
                    echo '</ul>';
                }
            }

            $this->render_similar_details( $post );

            // Metaboxes render inside WP's post-edit <form id="post">. HTML disallows
            // nested forms; in Gutenberg this resulted in the click being swallowed
            // (no submission at all). Use anchor links to admin-post.php instead —
            // nonce-protected GETs are the standard WP pattern for per-row actions.
            $reextract_url = wp_nonce_url(
                add_query_arg(
                    array( 'action' => 'ai4d_topics_reextract', 'post_id' => $post->ID ),
                    admin_url( 'admin-post.php' )
                ),
                self::NONCE_RE_EXTRACT
            );
            ?>
            <a href="<?php echo esc_url( $reextract_url ); ?>" class="button">Re-extract topics</a>
            <?php if ( $raw_topics ):
                $clear_url = wp_nonce_url(
                    add_query_arg(
                        array( 'action' => 'ai4d_topics_clear', 'post_id' => $post->ID ),
                        admin_url( 'admin-post.php' )
                    ),
                    self::NONCE_CLEAR
                );
                ?>
                <a href="<?php echo esc_url( $clear_url ); ?>" class="button" style="margin-left:6px"
                   onclick="return confirm('Remove all stored topics for this post?');">Clear topics</a>
            <?php endif; ?>
            <?php
        } catch ( \Throwable $e ) {
            AI4D_Topics_Log::append( 'admin_error', 0, 'admin render error in ' . __FUNCTION__ . ': ' . $e->getMessage() );
            echo '<p style="color:#a00"><strong>AI4D Topics:</strong> error rendering this section — see Tools → AI4D Topics Log.</p>';
        }
    }

    /** Consultation title for a group id, or '#id' when it can't be found. */
    private function consultation_label( $group ): string {
        $id = is_scalar( $group ) ? (int) $group : 0;
        if ( $id <= 0 ) {
            return '';
        }
        $members = AI4D_Topics_Consultations::members();
        $title   = (string) ( $members['consultations'][ $id ]['title'] ?? '' );
        if ( $title === '' ) {
            $post  = get_post( $id );
            $title = $post ? (string) $post->post_title : '';
        }
        return $title !== '' ? $title : '#' . $id;
    }

    /** Group sent, last sent, out of date, and the stored suggestions (spec 6.8). */
    private function render_similar_details( WP_Post $post ): void {
        $settings = AI4D_Topics_Settings::get_all();
        $group    = (string) get_post_meta( $post->ID, '_ai4d_group', true );
        $sent_at  = (int) get_post_meta( $post->ID, '_ai4d_extracted_at', true );
        $sent     = (string) get_post_meta( $post->ID, '_ai4d_sent_hash', true ) !== '';

        if ( $group !== '' ) {
            echo '<p><strong>Group sent:</strong> ' . esc_html( $this->consultation_label( $group ) ) . '</p>';
        }
        if ( $sent && $sent_at > 0 ) {
            echo '<p><strong>Last sent:</strong> ' . esc_html( date_i18n( 'Y-m-d H:i', $sent_at ) ) . '</p>';
        }
        if ( AI4D_Topics_Settings::runner_active( $settings ) && $this->extractor->is_out_of_date( $post->ID ) ) {
            echo '<p><strong style="color:#b26200">Out of date</strong> <small>(will be re-sent in the background)</small></p>';
        }

        $retry = json_decode( (string) get_post_meta( $post->ID, '_ai4d_similar_retry', true ), true );
        if ( is_array( $retry ) && ! empty( $retry['code'] ) ) {
            echo '<p style="color:#a00">Suggestions: last fetch failed (' . esc_html( (string) $retry['code'] ) . ')</p>';
        }

        $stored = AI4D_Topics_Suggestions::get( $post->ID );
        if ( $stored === null ) {
            return;
        }
        if ( ! empty( $settings['similar_show'] ) && empty( $settings['send_groups'] ) ) {
            echo '<p><em>Not shown on the site while "Send consultation" is off.</em></p>';
        }
        // From post meta only; every row evaluated, so a greyed row says why.
        $sections = AI4D_Topics_Renderer::similar_sections( $post, $settings, true );
        $fetched  = ', fetched ' . date_i18n( 'Y-m-d H:i', (int) ( $stored['fetched_at'] ?? 0 ) )
                  . ', profile ' . (string) ( $stored['profile'] ?? '—' );
        if ( $sections['other'] !== null ) {
            $this->render_similar_section( 'Other consultations', $sections['other'], $fetched, true );
        }
        if ( $sections['same'] !== null ) {
            // Its own fetch time: after a Re-extract click it is older than the other list's.
            $same_fetched = ', fetched ' . date_i18n( 'Y-m-d H:i', (int) ( $stored['same']['fetched_at'] ?? 0 ) );
            $this->render_similar_section( 'Same consultation', $sections['same'], $same_fetched, false );
        }
    }

    /** One suggestions section of the metabox: heading, note, rows (greyed with a reason when not shown). */
    private function render_similar_section( string $heading, array $section, string $extra, bool $with_consultation ): void {
        $threshold = $section['threshold'] === null ? '—' : (string) $section['threshold'];
        echo '<p><strong>' . esc_html( $heading ) . '</strong> <small>('
            . esc_html( ltrim( $extra, ', ' ) . ( $extra !== '' ? ', ' : '' ) . 'threshold ' . $threshold )
            . ')</small></p>';
        $notes = array(
            'switch_off'      => 'Not shown: same-consultation switch is off',
            'standard_clause' => 'Not shown: the toolkit treats this article as a standard clause',
            'no_threshold'    => 'Not shown: no threshold (Toolkit default has none on the active profile)',
            'group_changed'   => "Not shown: the article's consultation has changed since the fetch",
        );
        if ( is_string( $section['note'] ) && isset( $notes[ $section['note'] ] ) ) {
            echo '<p><em>' . esc_html( $notes[ $section['note'] ] ) . '</em></p>';
        }
        $reasons = array(
            'hidden'           => '(hidden on the page)',
            'neighbour'        => '(next to this article)',
            'prefix'           => '(title prefix excluded)',
            'duplicate'        => '(shown under same consultation)',
            'per_consultation' => '(another item from this consultation is shown)',
            'over_count'       => '(beyond the item count)',
        );
        if ( empty( $section['rows'] ) ) {
            echo '<p>None.</p>';
            return;
        }
        echo '<ul style="margin-left:1em">';
        foreach ( $section['rows'] as $row ) {
            $item  = is_array( $row['item'] ?? null ) ? $row['item'] : array();
            $other = $row['post'] ?? null;
            $title = $other instanceof WP_Post ? get_the_title( $other ) : '';
            $label = $title !== '' ? $title : '#' . ( isset( $item['id'] ) && is_numeric( $item['id'] ) ? (int) $item['id'] : 0 );
            $cons  = $with_consultation ? $this->consultation_label( $item['group'] ?? null ) : '';
            $grey  = empty( $row['shown'] );
            $why   = ( $grey && isset( $row['reason'], $reasons[ $row['reason'] ] ) ) ? $reasons[ $row['reason'] ] : '';
            echo '<li' . ( $grey ? ' style="color:#888"' : '' ) . '>' . esc_html( $label )
                . ' <small>(' . esc_html( number_format( (float) ( $item['score'] ?? 0 ), 2 ) ) . ')</small>'
                . ( $cons !== '' ? '<br><small>' . esc_html( $cons ) . '</small>' : '' )
                . ( $why !== '' ? ' <em>' . esc_html( $why ) . '</em>' : '' )
                . '</li>';
        }
        echo '</ul>';
    }

    public function handle_reextract_action(): bool {
        // Read from $_REQUEST: link-based invocation passes nonce + post_id in the
        // query string ($_GET); $_REQUEST covers both link and any legacy POST callers.
        if ( ! isset( $_REQUEST['_wpnonce'] ) ) {
            return false;
        }
        if ( ! wp_verify_nonce( $_REQUEST['_wpnonce'], self::NONCE_RE_EXTRACT ) ) {
            return false;
        }
        if ( ! current_user_can( 'edit_posts' ) ) {
            return false;
        }
        $post_id = isset( $_REQUEST['post_id'] ) ? (int) $_REQUEST['post_id'] : 0;
        if ( ! $post_id ) {
            return false;
        }
        // 'manual': tries even while the toolkit is marked unavailable, and is
        // never skipped as a duplicate (spec 6.0 points 9 and 10).
        // run() never throws; refresh() has no catch-all of its own, so this
        // handler (a click, never a save) catches around the pair.
        try {
            $outcome = $this->extractor->run( $post_id, 'manual' );
            if ( $outcome === AI4D_Topics_Extractor::OUTCOME_SENT ) {
                $suggestions = $this->suggestions();
                $result      = $suggestions->refresh( $post_id, false ); // one request: the stored "same" stays
                $error       = $suggestions->last_error();
                if ( $result === AI4D_Topics_Suggestions::FAILED ) {
                    AI4D_Topics_Log::append( 'failure', $post_id, 'suggestions fetch failed: '
                        . ( $error['code'] ?? 'unknown' ) . ( ! empty( $error['class'] ) ? ' (' . $error['class'] . ')' : '' ) );
                } elseif ( $result === AI4D_Topics_Suggestions::RESEND_404 || $result === AI4D_Topics_Suggestions::MISSING_AFTER_RESEND ) {
                    AI4D_Topics_Log::append( 'failure', $post_id, 'suggestions: the toolkit has no similarity row for this article ('
                        . ( $error['code'] ?? 'not_found' ) . ')' );
                }
            }
        } catch ( \Throwable $e ) {
            AI4D_Topics_Log::append( 'admin_error', $post_id, 'admin re-extract error: ' . $e->getMessage() );
            return false;
        }
        return true;
    }

    public function register_column( array $columns ): array {
        $columns['ai4d_topics'] = 'Topics';
        return $columns;
    }

    public function render_column( string $column, int $post_id ): void {
        if ( $column !== 'ai4d_topics' ) {
            return;
        }
        try {
            // Display priority: topics > real failure > skipped/none.
            // - Topics present → green dot + count (last-known-good wins over later skips)
            // - No topics + real backend failure → red dot
            // - No topics + skipped (eligibility gate rejected) → dash, since "skipped"
            //   is a config state rather than an alert: when the backend isn't configured
            //   yet, every published post is "skipped" and a screen of red dots is noise.
            $raw = get_post_meta( $post_id, '_ai4d_topics', true );
            if ( $raw ) {
                $topics = json_decode( $raw, true );
                $count  = is_array( $topics ) ? count( $topics ) : 0;
                if ( $count === 0 ) {
                    echo '—';  // successful extraction with zero matches reads visually like "no extraction" — by design
                    return;
                }
                echo '<span style="color:#28a745">●</span> ' . (int) $count;
                return;
            }
            $error = get_post_meta( $post_id, '_ai4d_extraction_error', true );
            if ( $error && strpos( $error, 'skipped: ' ) !== 0 ) {
                echo '<span style="color:#dc3545" title="' . esc_attr( $error ) . '">●</span>';
                return;
            }
            echo '—';
        } catch ( \Throwable $e ) {
            AI4D_Topics_Log::append( 'admin_error', 0, 'admin render error in ' . __FUNCTION__ . ': ' . $e->getMessage() );
            echo '<p style="color:#a00"><strong>AI4D Topics:</strong> error rendering this section — see Tools → AI4D Topics Log.</p>';
        }
    }

    public function register_log_viewer_page(): void {
        add_management_page(
            'AI4D Topics Log',
            'AI4D Topics Log',
            'manage_options',
            self::LOG_VIEWER_SLUG,
            array( $this, 'render_log_viewer' )
        );
    }

    public function register_metabox_for_current_screen(): void {
        try {
            foreach ( AI4D_Topics_Settings::processed_types() as $type ) {
                add_action( 'add_meta_boxes_' . $type, array( $this, 'register_metabox' ) );
            }
        } catch ( \Throwable $e ) {
            AI4D_Topics_Log::append( 'admin_error', 0, 'admin hook error in ' . __FUNCTION__ . ': ' . $e->getMessage() );
        }
    }

    public function handle_reextract_action_and_redirect(): void {
        $ok = $this->handle_reextract_action();
        $post_id = isset( $_REQUEST['post_id'] ) ? (int) $_REQUEST['post_id'] : 0;
        $redirect = $post_id ? get_edit_post_link( $post_id, 'raw' ) : admin_url();
        if ( $redirect ) {
            $redirect = add_query_arg( 'ai4d_topics_reextracted', $ok ? '1' : '0', $redirect );
            wp_safe_redirect( $redirect );
            exit;
        }
        wp_safe_redirect( admin_url() );
        exit;
    }

    public function handle_clear_action(): bool {
        if ( ! isset( $_REQUEST['_wpnonce'] ) ) {
            return false;
        }
        if ( ! wp_verify_nonce( $_REQUEST['_wpnonce'], self::NONCE_CLEAR ) ) {
            return false;
        }
        if ( ! current_user_can( 'edit_posts' ) ) {
            return false;
        }
        $post_id = isset( $_REQUEST['post_id'] ) ? (int) $_REQUEST['post_id'] : 0;
        if ( ! $post_id ) {
            return false;
        }
        // Topics only: the send state (sent/failed hash, group) and suggestions stay,
        // so the runner doesn't bring the topics back within minutes (spec 6.4).
        foreach ( AI4D_Topics_Extractor::TOPIC_META_KEYS as $key ) {
            delete_post_meta( $post_id, $key );
        }
        AI4D_Topics_Log::append( 'cleared', $post_id, 'topics cleared by admin' );
        return true;
    }

    public function handle_clear_action_and_redirect(): void {
        $ok = $this->handle_clear_action();
        $post_id = isset( $_REQUEST['post_id'] ) ? (int) $_REQUEST['post_id'] : 0;
        $redirect = $post_id ? get_edit_post_link( $post_id, 'raw' ) : admin_url();
        if ( $redirect ) {
            $redirect = add_query_arg( 'ai4d_topics_cleared', $ok ? '1' : '0', $redirect );
            wp_safe_redirect( $redirect );
            exit;
        }
        wp_safe_redirect( admin_url() );
        exit;
    }

    public function render_log_viewer(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Insufficient permissions' );
        }
        try {
            $events = AI4D_Topics_Log::get_all();
            ?>
            <div class="wrap">
                <h1>AI4D Topics — Event Log</h1>
                <p>Most recent <?php echo (int) AI4D_Topics_Log::MAX_ENTRIES; ?> events. Failures are recoverable via the per-article "Re-extract topics" button on the edit screen.</p>
                <table class="widefat striped">
                    <thead><tr><th>Time</th><th>Type</th><th>Post</th><th>Message</th></tr></thead>
                    <tbody>
                        <?php if ( empty( $events ) ): ?>
                            <tr><td colspan="4">No events yet.</td></tr>
                        <?php endif; ?>
                        <?php foreach ( $events as $e ): ?>
                            <tr>
                                <td><?php echo esc_html( date_i18n( 'Y-m-d H:i:s', (int) $e['timestamp'] ) ); ?></td>
                                <td><?php echo esc_html( $e['type'] ); ?></td>
                                <td>
                                    <?php
                                    $link = get_edit_post_link( (int) $e['post_id'] );
                                    if ( $link ) {
                                        echo '<a href="' . esc_url( $link ) . '">#' . (int) $e['post_id'] . '</a>';
                                    } else {
                                        echo '#' . (int) $e['post_id'];
                                    }
                                    ?>
                                </td>
                                <td><?php echo esc_html( $e['message'] ); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
        } catch ( \Throwable $e ) {
            AI4D_Topics_Log::append( 'admin_error', 0, 'admin render error in ' . __FUNCTION__ . ': ' . $e->getMessage() );
            echo '<p style="color:#a00"><strong>AI4D Topics:</strong> error rendering this section — see Tools → AI4D Topics Log.</p>';
        }
    }
}
