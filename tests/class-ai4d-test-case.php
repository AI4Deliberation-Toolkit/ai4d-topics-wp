<?php
/**
 * Base test case: keeps the plugin's own save hook and static memos from
 * acting behind a test's back. Not named test-*.php, so PHPUnit doesn't collect it.
 */
abstract class AI4D_Topics_Test_Case extends WP_UnitTestCase {

    public function setUp(): void {
        parent::setUp();

        // factory->post->create( publish ) would otherwise extract through the
        // plugin's hook. Save-path tests re-add it explicitly.
        remove_action( 'transition_post_status', array( ai4d_topics_extractor(), 'on_transition_post_status' ), 10 );

        if ( class_exists( 'AI4D_Topics_Consultations' ) ) {
            AI4D_Topics_Consultations::reset();
        }
    }
}
