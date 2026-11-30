/* global AI4DRunner, jQuery */
( function ( $ ) {
    'use strict';

    // Localized data is enqueued separately; bail safely if absent.
    if ( typeof AI4DRunner === 'undefined' ) { return; }

    var BUSY_WAIT_MS = 5000;
    var MAX_RETRIES = 3;
    var running = false;
    var busyInARow = 0;
    var retries = 0;
    var totals = { sent: 0, failed: 0, skipped: 0, refreshed: 0 };

    function say( msg ) {
        $( '#ai4d-runner-status' ).text( msg );
    }

    function stop( msg ) {
        running = false;
        $( '#ai4d-runner-now' ).prop( 'disabled', false );
        say( msg );
    }

    function summary() {
        return 'sent ' + totals.sent + ', failed ' + totals.failed +
            ', skipped ' + totals.skipped + ', suggestions refreshed ' + totals.refreshed;
    }

    var STOPS = {
        done: 'Finished - nothing more is due.',
        paused: 'Stopped - sending is paused or the toolkit is marked unavailable. Try again later.',
        no_progress: 'Stopped - work is due but no call could start. See the event log.',
        late: 'Stopped - this request had no time left. Try again.',
        inactive: 'Not active - see the reason above.',
        not_configured: 'Not active - the connection is not configured.',
        dry_run: 'Not active - dry-run is on.',
        error: 'Stopped - a server error. See the event log.'
    };

    function loop() {
        if ( ! running ) { return; }
        $.post( AI4DRunner.ajaxurl, { action: 'ai4d_topics_runner_now', nonce: AI4DRunner.nonce } )
            .done( function ( res ) {
                if ( ! res || ! res.success ) {
                    stop( res && res.data && res.data.message ? res.data.message : 'Stopped - server error.' );
                    return;
                }
                retries = 0;
                var d = res.data;

                if ( d.status === 'busy' ) {
                    busyInARow++;
                    if ( busyInARow >= 2 ) {
                        stop( 'Stopped - another process holds the lock. Try again in a minute. (' + summary() + ')' );
                        return;
                    }
                    say( 'Another process holds the lock; waiting 5 s...' );
                    setTimeout( loop, BUSY_WAIT_MS );
                    return;
                }
                busyInARow = 0;

                totals.sent += d.sent || 0;
                totals.failed += d.failed || 0;
                totals.skipped += d.skipped || 0;
                totals.refreshed += d.refreshed || 0;

                if ( d.status === 'more' ) {
                    say( 'Running... ' + summary() + ', ' + ( d.remaining || 0 ) + ' left' );
                    loop();
                    return;
                }
                stop( ( STOPS[ d.status ] || ( 'Stopped (' + d.status + ').' ) ) + ' (' + summary() + ')' );
            } )
            .fail( function () {
                retries++;
                if ( retries > MAX_RETRIES ) {
                    stop( 'Stopped after repeated errors - see the event log. (' + summary() + ')' );
                    return;
                }
                setTimeout( loop, 1000 * retries );
            } );
    }

    $( '#ai4d-runner-now' ).on( 'click', function ( e ) {
        e.preventDefault();
        if ( running ) { return; }
        running = true;
        busyInARow = 0;
        retries = 0;
        totals = { sent: 0, failed: 0, skipped: 0, refreshed: 0 };
        $( this ).prop( 'disabled', true );
        say( 'Running...' );
        loop();
    } );
} )( jQuery );
