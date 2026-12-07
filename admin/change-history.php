<?php
/**
 * Change history + before/after comparison for the Analytics screen.
 *
 * The history itself lives in Claude Bridge (1.12.5+), shared by every plugin
 * and every Claude chat that touches this site, so the same change shows up
 * wherever it is relevant. This file only reads and writes through the bridge's
 * public helpers and never touches its storage directly.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

const AS_CH_WINDOWS     = [ 7, 14, 30, 90 ];
const AS_CH_DEFAULT_WIN = 14;
/* Below this there is not enough traffic for a comparison to mean anything. */
const AS_CH_MIN_VISITS  = 30;
const AS_CH_MIN_SUBS    = 5;
/* A conversion-rate move smaller than this is noise, not a result. */
const AS_CH_NOISE       = 0.10;
/* Visits moving this much, while submissions barely move, means the traffic
   changed — not the form. The conversion rate then moves on its own. */
const AS_CH_TRAFFIC_SHIFT = 0.40;
const AS_CH_SUBS_STEADY   = 0.15;

function as_ch_available(): bool {
    return function_exists( 'cb_get_changes' ) && function_exists( 'cb_log_change' ) && function_exists( 'cb_delete_change' );
}

/** Newest first. Returns [] when the bridge is missing, never an error. */
function as_ch_list( array $args = [] ): array {
    if ( ! function_exists( 'cb_get_changes' ) ) return [];
    $rows = cb_get_changes( $args );
    if ( is_wp_error( $rows ) || ! is_array( $rows ) ) return [];
    usort( $rows, static fn( $a, $b ) => strcmp( (string) ( $b['date'] ?? '' ), (string) ( $a['date'] ?? '' ) ) );
    return $rows;
}

function as_ch_get( string $id ): ?array {
    foreach ( as_ch_list() as $row ) {
        if ( (string) ( $row['id'] ?? '' ) === $id ) return $row;
    }
    return null;
}

/* ── Type badges ── */
function as_ch_type_label( string $type ): string {
    return [ 'form' => 'Form', 'landing' => 'Landing page', 'website' => 'Website' ][ $type ] ?? ucfirst( $type ?: 'Website' );
}

/* ── Before / after ───────────────────────────────────────────
   Equal windows either side of the change, never counting the change day
   itself: that day is half old and half new. When the change is too recent
   for the full window, both sides shrink together so like is compared with
   like, and the screen says how many days it actually had. */
function as_ch_windows( string $change_date, int $win, string $today = '' ): array {
    $today = $today ?: current_time( 'Y-m-d' );
    $day   = substr( $change_date, 0, 10 );

    $days_after = (int) floor( ( strtotime( $today ) - strtotime( $day ) ) / 86400 );
    $actual     = max( 0, min( $win, $days_after ) );

    return [
        'win'        => $win,
        'actual'     => $actual,
        'partial'    => $actual < $win,
        'change_day' => $day,
        'before'     => [
            date( 'Y-m-d', strtotime( $day . ' -' . $actual . ' days' ) ),
            date( 'Y-m-d', strtotime( $day . ' -1 day' ) ),
        ],
        'after'      => [
            date( 'Y-m-d', strtotime( $day . ' +1 day' ) ),
            date( 'Y-m-d', strtotime( $day . ' +' . max( 1, $actual ) . ' days' ) ),
        ],
    ];
}

/** Percentage change from $a to $b, or null when there is no baseline. */
function as_ch_delta( float $a, float $b ): ?float {
    if ( $a == 0.0 ) return $b == 0.0 ? 0.0 : null;
    return round( ( $b - $a ) / $a * 100, 1 );
}

/**
 * The verdict, judged on conversion rate.
 * Returns [ key, label, tone, why ] — tone drives colour, and every tone is
 * also spelled out in words so colour is never the only signal.
 */
function as_ch_verdict( array $before, array $after, array $w ): array {
    $dv = as_ch_delta( (float) $before['views'],     (float) $after['views'] );
    $ds = as_ch_delta( (float) $before['submitted'], (float) $after['submitted'] );
    /* judged on started → lead, the rate the client calls conversion */
    $rb = (float) ( $before['conv_start'] ?? $before['conv'] );
    $ra = (float) ( $after['conv_start']  ?? $after['conv'] );
    $d  = as_ch_delta( $rb, $ra );
    $pts = round( $ra - $rb, 1 );

    /* Said the same way every time: what actually happened, in counts. */
    $plain = sprintf(
        'Before: %s started the form and %s sent it. After: %s started and %s sent it.',
        number_format( $before['starts'] ?? 0 ), number_format( $before['submitted'] ),
        number_format( $after['starts'] ?? 0 ),  number_format( $after['submitted'] )
    );

    if ( $w['actual'] < 3 ) {
        return [ 'early', 'Too early', 'muted', 'Less than 3 days since the change.', $plain ];
    }

    /* Submissions without a single recorded visit means visit tracking was
       down for that stretch, not that the form converted perfectly. Any
       percentage built on it would be nonsense. */
    if ( ( $before['views'] === 0 && $before['submitted'] > 0 ) || ( $after['views'] === 0 && $after['submitted'] > 0 ) ) {
        $which = $after['views'] === 0 ? 'after' : 'before';
        return [ 'nodata', 'Cannot compare', 'muted',
            'Visits were not recorded in the ' . $which . ' window, so there is no conversion rate to compare.',
            $plain . ' Submissions are counted from the entries table, which is why they survived.' ];
    }

    /* Days the tracker missed are already left out. If they were most of a
       window, what remains is too small a slice of it to judge from. */
    $mb = isset( $before['missed_days'] ) ? count( $before['missed_days'] ) : (int) ( $before['missed'] ?? 0 );
    $ma = isset( $after['missed_days'] )  ? count( $after['missed_days'] )  : (int) ( $after['missed'] ?? 0 );
    if ( $w['actual'] > 0 && ( $mb * 2 > $w['actual'] || $ma * 2 > $w['actual'] ) ) {
        $side = $ma * 2 > $w['actual'] ? 'after' : 'before';
        return [ 'thin', 'Not enough data', 'muted',
            sprintf( 'Most of the %s window (%d of %d days) has no visit data, so there are too few clean days to judge.',
                $side, $side === 'after' ? $ma : $mb, $w['actual'] ),
            $plain ];
    }

    $thin = $before['views'] < AS_CH_MIN_VISITS || $after['views'] < AS_CH_MIN_VISITS
         || $before['submitted'] < AS_CH_MIN_SUBS || $after['submitted'] < AS_CH_MIN_SUBS;
    if ( $thin ) {
        return [ 'thin', 'Not enough data', 'muted',
            sprintf( 'Needs at least %d visits and %d submissions in both windows.', AS_CH_MIN_VISITS, AS_CH_MIN_SUBS ),
            $plain ];
    }
    if ( $d === null ) {
        return [ 'thin', 'Not enough data', 'muted', 'No conversions before the change to compare against.', $plain ];
    }

    /* The trap this screen fell into: visits halved while submissions held,
       so the conversion rate "doubled" and it read as a win. It is a traffic
       story, and the form cannot be judged from it. */
    if ( $dv !== null && abs( $dv ) >= AS_CH_TRAFFIC_SHIFT * 100
         && ( $ds === null || abs( $ds ) < AS_CH_SUBS_STEADY * 100 ) ) {
        return [ 'traffic', 'Traffic changed, not the form', 'muted',
            sprintf( 'Visits %+.1f%% while submissions only moved %+.1f%%.', $dv, $ds ?? 0 ),
            sprintf(
                'Visits moved a lot while leads barely did, so any change in the rate comes from traffic, not from the form. %s',
                $plain
            ) ];
    }

    $line = sprintf( 'Conversion %s%% → %s%% (%+.1f points).', number_format( $rb, 1 ), number_format( $ra, 1 ), $pts );
    if ( abs( $d ) < AS_CH_NOISE * 100 ) {
        return [ 'flat', 'No clear change', 'flat', $line . ' Too small to call — inside normal week-to-week movement.', $plain ];
    }
    return $d > 0
        ? [ 'up',   'Improved', 'good', $line, $plain ]
        : [ 'down', 'Declined', 'bad',  $line, $plain ];
}

/**
 * Does either window sit over a stretch where submissions exist but no visits?
 * That is what a broken tracker looks like from here, and every percentage
 * built across it is meaningless. Returns a sentence, or '' when all is well.
 */
function as_ch_tracking_gap( array $w, string $page_f = '' ): string {
    foreach ( [ 'before', 'after' ] as $side ) {
        $m = as_an_metrics( $w[ $side ][0], $w[ $side ][1], $page_f );
        if ( $m['views'] === 0 && $m['submitted'] > 0 ) {
            return sprintf(
                'The %s window (%s → %s) recorded %s submissions and no visits at all, so the funnel and the conversion rate cannot be read for it.',
                $side, $w[ $side ][0], $w[ $side ][1], number_format( $m['submitted'] )
            );
        }
        /* A partial outage: far more submissions than the visits would allow. */
        if ( $m['views'] > 0 && $m['submitted'] > $m['views'] ) {
            return sprintf(
                'The %s window (%s → %s) shows %s submissions against only %s recorded visits, so some visits were not tracked.',
                $side, $w[ $side ][0], $w[ $side ][1], number_format( $m['submitted'] ), number_format( $m['views'] )
            );
        }
    }
    return '';
}

/** Everything the compare view needs for one change. */
function as_ch_compare( array $change, int $win, string $page_f = '' ): array {
    $w      = as_ch_windows( (string) $change['date'], $win );
    /* Days the tracker missed are left out of each window, so a rate never
       divides complete leads by incomplete visits. */
    $gap_b  = as_an_gap_days( $w['before'][0], $w['before'][1], $page_f );
    $gap_a  = as_an_gap_days( $w['after'][0],  $w['after'][1],  $page_f );
    $before = as_an_metrics( $w['before'][0], $w['before'][1], $page_f, $gap_b );
    $after  = as_an_metrics( $w['after'][0],  $w['after'][1],  $page_f, $gap_a );
    $before['missed_days'] = $gap_b;
    $after['missed_days']  = $gap_a;

    /* Another change inside either window muddies the result — say so. */
    $overlap = [];
    foreach ( as_ch_list() as $other ) {
        if ( (string) $other['id'] === (string) $change['id'] ) continue;
        $d = substr( (string) $other['date'], 0, 10 );
        if ( ( $d >= $w['before'][0] && $d <= $w['before'][1] ) || ( $d >= $w['after'][0] && $d <= $w['after'][1] ) ) {
            $overlap[] = $other;
        }
    }
    return [
        'change'  => $change,
        'windows' => $w,
        'before'  => $before,
        'after'   => $after,
        'verdict' => as_ch_verdict( $before, $after, $w ),
        'overlap' => $overlap,
    ];
}

/** The 14-day verdict shown as each row's impact badge. */
function as_ch_impact( array $change, string $page_f = '' ): array {
    $w = as_ch_windows( (string) $change['date'], AS_CH_DEFAULT_WIN );
    if ( $w['actual'] < 3 ) return [ 'early', 'Too early', 'muted', '' ];

    /* Read the whole span once and sum the two windows from it, so a long
       history does not mean a query per badge. */
    $series = as_an_day_series( $w['before'][0], $w['after'][1], $page_f );
    return as_ch_verdict(
        as_an_sum_days( $series, $w['before'][0], $w['before'][1] ),
        as_an_sum_days( $series, $w['after'][0],  $w['after'][1] ),
        $w
    );
}

/* ── Add / edit / delete, from the Analytics screen ── */
add_action( 'admin_post_as_ch_save',   'as_ch_handle_save' );
add_action( 'admin_post_as_ch_delete', 'as_ch_handle_delete' );

function as_ch_back_url( string $notice = '' ): string {
    $url = admin_url( 'admin.php?page=as-analytics' );
    foreach ( [ 'as_range', 'as_from', 'as_to', 'as_page' ] as $k ) {
        if ( ! empty( $_POST[ $k ] ) ) $url = add_query_arg( $k, sanitize_text_field( wp_unslash( $_POST[ $k ] ) ), $url );
    }
    if ( $notice !== '' ) $url = add_query_arg( 'as_ch_msg', $notice, $url );
    return $url . '#as-change-history';
}

function as_ch_handle_save(): void {
    if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Unauthorized' );
    check_admin_referer( 'as_ch_save' );
    if ( ! as_ch_available() ) {
        wp_safe_redirect( as_ch_back_url( 'nobridge' ) );
        exit;
    }

    $pages = array_values( array_filter( array_map( 'trim', explode( "\n", (string) wp_unslash( $_POST['pages'] ?? '' ) ) ) ) );
    $entry = [
        'date'    => sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) ),
        'form'    => sanitize_key( $_POST['form'] ?? '' ),
        'type'    => sanitize_key( $_POST['type'] ?? 'form' ),
        'title'   => sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) ),
        'before'  => sanitize_textarea_field( wp_unslash( $_POST['before'] ?? '' ) ),
        'after'   => sanitize_textarea_field( wp_unslash( $_POST['after'] ?? '' ) ),
        'details' => sanitize_textarea_field( wp_unslash( $_POST['details'] ?? '' ) ),
        'pages'   => $pages,
        'source'  => 'manual',
    ];
    $id = sanitize_text_field( wp_unslash( $_POST['id'] ?? '' ) );
    if ( $id !== '' ) $entry['id'] = $id;          /* same id = edit in place */

    /* The bridge treats the same title on the same day for the same form as
       the change already logged, and keeps the first one. Say so rather than
       reporting an add that did not happen. */
    $existing = wp_list_pluck( as_ch_list(), 'id' );
    $res      = cb_log_change( $entry );

    if ( is_wp_error( $res ) )            $msg = 'error';
    elseif ( $id !== '' )                 $msg = 'updated';
    elseif ( in_array( $res['id'] ?? '', $existing, true ) ) $msg = 'duplicate';
    else                                  $msg = 'added';

    wp_safe_redirect( as_ch_back_url( $msg ) );
    exit;
}

function as_ch_handle_delete(): void {
    if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Unauthorized' );
    check_admin_referer( 'as_ch_delete' );
    if ( as_ch_available() ) cb_delete_change( sanitize_text_field( wp_unslash( $_POST['id'] ?? '' ) ) );
    wp_safe_redirect( as_ch_back_url( 'deleted' ) );
    exit;
}

/* ── Auto-log: a settings change that visitors can feel ──
   Called from the settings save with the before and after values. Silent when
   the bridge is missing, and never allowed to break a save. */
function as_ch_auto_log( string $field_label, string $before, string $after, string $form = '', string $details = '' ): void {
    if ( ! function_exists( 'cb_log_change' ) ) return;
    if ( trim( $before ) === trim( $after ) ) return;
    try {
        cb_log_change( [
            'date'    => current_time( 'Y-m-d H:i' ),
            'form'    => $form,
            'type'    => 'form',
            'title'   => 'Form settings: ' . $field_label . ' changed',
            'before'  => $before,
            'after'   => $after,
            'details' => $details ?: 'Saved in WordPress admin (AutoShippers Forms settings).',
            'source'  => 'auto',
        ] );
    } catch ( \Throwable $e ) { /* analytics must never break a save */ }
}

/* ═══════════════════════════════════════════════════════════════
   RENDERING
   Badges carry a word as well as a colour, rows expand with <details> so
   they work from the keyboard, and every control has a real label.
   ═══════════════════════════════════════════════════════════════ */

function as_ch_badge( array $v ): string {
    return sprintf(
        '<span class="as-ch-badge tone-%s" title="%s">%s</span>',
        esc_attr( $v[2] ), esc_attr( $v[3] ?? '' ), esc_html( $v[1] )
    );
}

/** One number, before vs after, with the direction spelled out. */
function as_ch_stat( string $label, $before, $after, bool $is_pct = false, bool $hero = false ): string {
    /* A rate moves in points (23% → 26% is +3 points), a count in percent.
       Mixing them is how "+115%" ended up on a rate that rose 27 points. */
    $d   = $is_pct ? round( (float) $after - (float) $before, 1 ) : as_ch_delta( (float) $before, (float) $after );
    $fmt = fn( $n ) => $is_pct ? number_format( (float) $n, 1 ) . '%' : number_format( (int) $n );
    if ( $d === null )      { $arrow = '–'; $tone = 'flat'; $word = 'no baseline'; }
    elseif ( $d > 0 )       { $arrow = '▲'; $tone = 'good'; $word = 'up';   }
    elseif ( $d < 0 )       { $arrow = '▼'; $tone = 'bad';  $word = 'down'; }
    else                    { $arrow = '–'; $tone = 'flat'; $word = 'unchanged'; }

    $unit = $is_pct ? sprintf( '%+.1f points', (float) $d ) : sprintf( '%+.1f%% %s', (float) $d, $word );
    return '<div class="as-ch-stat' . ( $hero ? ' hero' : '' ) . '">'
        . '<div class="lbl">' . esc_html( $label ) . '</div>'
        . '<div class="nums"><span class="b">' . esc_html( $fmt( $before ) ) . '</span>'
        . '<span class="arrow" aria-hidden="true">→</span>'
        . '<span class="a">' . esc_html( $fmt( $after ) ) . '</span></div>'
        . '<div class="delta tone-' . esc_attr( $tone ) . '">'
        . '<span aria-hidden="true">' . $arrow . '</span> '
        . esc_html( $d === null ? 'no baseline' : $unit )
        . '</div></div>';
}

/** The compare panel: headline numbers and the funnel, before vs after. */
function as_ch_render_compare( array $cmp, string $base_url ): void {
    $c = $cmp['change']; $w = $cmp['windows']; $b = $cmp['before']; $a = $cmp['after']; $v = $cmp['verdict'];
    [ $rows_b ] = as_an_funnel_rows( $b );
    [ $rows_a ] = as_an_funnel_rows( $a );
    $off = remove_query_arg( [ 'as_cmp', 'as_win' ], $base_url );
    ?>
    <div class="as-card as-ch-compare">
        <div class="as-ch-cmp-head">
            <div>
                <div class="as-ch-cmp-title">Before / after — <?= esc_html( $c['title'] ) ?></div>
                <div class="as-ch-cmp-sub">
                    Changed <?= esc_html( mysql2date( 'j M Y', $c['date'] ) ) ?>.
                    <?= esc_html( $w['actual'] ) ?> days before (<?= esc_html( $w['before'][0] ) ?> → <?= esc_html( $w['before'][1] ) ?>)
                    vs <?= esc_html( $w['actual'] ) ?> days after (<?= esc_html( $w['after'][0] ) ?> → <?= esc_html( $w['after'][1] ) ?>).
                    <?php if ( $w['partial'] ): ?>
                        <strong><?= esc_html( $w['actual'] ) ?> days after so far</strong> — the window shrinks on both sides to stay fair.
                    <?php endif; ?>
                </div>
            </div>
            <div class="as-ch-cmp-actions">
                <span class="as-ch-winpick" role="group" aria-label="Comparison window">
                    <?php foreach ( AS_CH_WINDOWS as $n ):
                        $url = add_query_arg( [ 'as_cmp' => $c['id'], 'as_win' => $n ], $base_url ); ?>
                        <a href="<?= esc_url( $url ) ?>#as-change-history" class="<?= $w['win'] === $n ? 'active' : '' ?>"
                           <?= $w['win'] === $n ? 'aria-current="true"' : '' ?>><?= (int) $n ?>d</a>
                    <?php endforeach; ?>
                </span>
                <a class="button" href="<?= esc_url( $off ) ?>#as-change-history">Exit compare</a>
            </div>
        </div>

        <div class="as-ch-verdict tone-<?= esc_attr( $v[2] ) ?>">
            <strong><?= esc_html( $v[1] ) ?></strong>
            <span><?= esc_html( $v[3] ) ?></span>
        </div>
        <?php if ( ! empty( $v[4] ) ): ?>
            <p class="as-ch-plain"><?= esc_html( $v[4] ) ?></p>
        <?php endif; ?>

        <?php
        /* Days the tracker missed were left out of the windows — say which. */
        $mb = $b['missed_days'] ?? []; $ma = $a['missed_days'] ?? [];
        if ( $mb || $ma ):
            $bits = [];
            if ( $mb ) $bits[] = count( $mb ) . ' from the before window (' . as_an_gap_label( $mb ) . ')';
            if ( $ma ) $bits[] = count( $ma ) . ' from the after window (' . as_an_gap_label( $ma ) . ')';
        ?>
            <div class="as-ch-warn"><strong>Some days are left out.</strong>
                Visits weren't recorded on <?= esc_html( implode( ' and ', $bits ) ) ?>, so those days aren't counted —
                otherwise their leads would be divided by visits that don't exist and the rates would come out too high.</div>
        <?php endif; ?>

        <?php if ( $cmp['overlap'] ) : ?>
            <div class="as-ch-warn">
                <strong>Another change happened in this window:</strong>
                <?= esc_html( implode( '; ', array_map( fn( $o ) => $o['title'] . ' (' . mysql2date( 'j M', $o['date'] ) . ')', $cmp['overlap'] ) ) ) ?>
            </div>
        <?php endif; ?>

        <div class="as-ch-stats">
            <?= as_ch_stat( 'Conversion · started → lead', $b['conv_start'], $a['conv_start'], true, true ) ?>
            <?= as_ch_stat( 'Visit → lead', $b['conv'], $a['conv'], true ) ?>
            <?= as_ch_stat( 'Started the form', $b['starts'], $a['starts'] ) ?>
            <?= as_ch_stat( 'Leads', $b['submitted'], $a['submitted'] ) ?>
        </div>

        <table class="as-ch-funnel">
            <caption class="screen-reader-text">Each step's conversion before and after the change</caption>
            <thead>
                <tr>
                    <th scope="col">Step</th>
                    <th scope="col">Before<span class="sub">people · % carried on</span></th>
                    <th scope="col">After<span class="sub">people · % carried on</span></th>
                    <th scope="col">Change<span class="sub">in % carried on</span></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ( $rows_b as $i => $row ):
                $rb = $row; $ra = $rows_a[ $i ] ?? [ 'cnt' => 0, 'of_prev' => 0 ];
                if ( $i === 0 ) {
                    /* the first row has no step above it: show how traffic moved */
                    $dv   = as_ch_delta( (float) $rb['cnt'], (float) $ra['cnt'] );
                    $cell = $dv === null ? '—' : sprintf( '%+.1f%% visitors', $dv );
                    $tone = 'flat';
                } else {
                    $pt   = (int) $ra['of_prev'] - (int) $rb['of_prev'];
                    $cell = sprintf( '%+d points', $pt );
                    $tone = abs( $pt ) < 3 ? 'flat' : ( $pt > 0 ? 'good' : 'bad' );
                }
            ?>
                <tr>
                    <th scope="row"><?= esc_html( $row['lbl'] ) ?></th>
                    <td><?= number_format( (int) $rb['cnt'] ) ?><?= $i ? ' · <b>' . (int) $rb['of_prev'] . '%</b>' : '' ?></td>
                    <td><?= number_format( (int) $ra['cnt'] ) ?><?= $i ? ' · <b>' . (int) $ra['of_prev'] . '%</b>' : '' ?></td>
                    <td class="tone-<?= esc_attr( $tone ) ?>"><?= esc_html( $cell ) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <p class="as-ch-caveat">
            Compares the same number of days before and after. Ad spend, seasonality and other changes
            can also move the numbers, so treat it as a signal, not proof.
        </p>
    </div>
    <?php
}

/** The history list, with add / edit / delete. */
function as_ch_render_section( array $range, string $page_f, string $base_url, string $cmp_id = '' ): void {
    ?>
    <div class="as-card" id="as-change-history">
        <div class="as-ch-head">
            <div>
                <div style="font-size:15px;font-weight:700;color:#1d2327;">Change History</div>
                <div style="font-size:11.5px;color:#9ca3af;">What changed on the site, and what it did to the numbers. Shared with the dashboard and with Claude.</div>
                <details class="as-ch-help">
                    <summary>What the tags mean, and how this list fills itself</summary>
                    <div>
                        <p><b>The coloured tag</b> on each change compares conversion — people who started the form and sent it — in the 14 days before that change against the 14 days after it. The change day itself isn't counted.</p>
                        <ul>
                            <li><span class="as-ch-badge tone-good">Improved</span> conversion rose by more than a tenth (e.g. 30% → 34%)</li>
                            <li><span class="as-ch-badge tone-bad">Declined</span> conversion fell by more than a tenth</li>
                            <li><span class="as-ch-badge tone-flat">No clear change</span> it moved less than that — normal week-to-week noise</li>
                            <li><span class="as-ch-badge tone-muted">Traffic changed, not the form</span> visits jumped or dropped while leads held steady, so the form can't be judged</li>
                            <li><span class="as-ch-badge tone-muted">Not enough data</span> fewer than 30 visits or 5 leads on one side</li>
                            <li><span class="as-ch-badge tone-muted">Too early</span> less than 3 days since the change</li>
                            <li><span class="as-ch-badge tone-muted">Cannot compare</span> visits weren't recorded in one of the windows</li>
                        </ul>
                        <p>Hover a tag for the exact numbers. Press <b>Compare before / after</b> on any change for the full breakdown, and to try 7, 30 or 90 days instead of 14.</p>
                        <p><b>It fills itself.</b> Saving this plugin's settings — the banner text or any field — logs the change automatically, and every change Claude makes to the site is logged too. Use <b>Add a change</b> for anything done elsewhere: an ad campaign starting, a price change, a page someone edited by hand.</p>
                    </div>
                </details>
            </div>
            <?php if ( as_ch_available() ): ?>
                <button type="button" class="button button-primary as-ch-toggle-add" aria-expanded="false" aria-controls="as-ch-add-form">Add a change</button>
            <?php endif; ?>
        </div>

        <?php if ( ! as_ch_available() ): ?>
            <div class="as-ch-warn" style="margin-top:12px">Change history needs Claude Bridge 1.12.5</div>
            </div>
            <?php return; ?>
        <?php endif; ?>

        <?php
        $msg = sanitize_key( $_GET['as_ch_msg'] ?? '' );
        $msgs = [ 'added' => 'Change added.', 'updated' => 'Change updated.', 'deleted' => 'Change deleted.',
                  'duplicate' => 'That change was already logged for the same day, so nothing was added. Edit the existing entry instead.',
                  'error' => 'That change could not be saved — check the date and title.',
                  'nobridge' => 'Change history needs Claude Bridge 1.12.5' ];
        $tone = in_array( $msg, [ 'error', 'nobridge' ], true ) ? 'error' : ( $msg === 'duplicate' ? 'warning' : 'success' );
        if ( isset( $msgs[ $msg ] ) ) : ?>
            <div class="notice notice-<?= esc_attr( $tone ) ?> inline" style="margin:12px 0 0"><p><?= esc_html( $msgs[ $msg ] ) ?></p></div>
        <?php endif; ?>

        <?php as_ch_render_form( 'as-ch-add-form', [], $range, $page_f ); ?>

        <?php
        $changes = as_ch_list();
        if ( ! $changes ) : ?>
            <p style="font-size:13px;color:#6b7280;margin:14px 0 0">
                Nothing logged yet. Add a change here, and anything Claude changes on the site appears automatically.
            </p>
        <?php else: ?>
        <div class="as-ch-list">
            <?php foreach ( $changes as $c ):
                $impact = as_ch_impact( $c, $page_f );
                $cmp_url = add_query_arg( [ 'as_cmp' => $c['id'], 'as_win' => AS_CH_DEFAULT_WIN ], $base_url );
                $is_cmp  = $cmp_id === (string) $c['id'];
            ?>
            <details class="as-ch-row <?= $is_cmp ? 'is-comparing' : '' ?>" <?= $is_cmp ? 'open' : '' ?>>
                <summary>
                    <span class="date"><?= esc_html( mysql2date( 'j M Y', $c['date'] ) ) ?></span>
                    <span class="title"><?= esc_html( $c['title'] ) ?></span>
                    <span class="where"><?= esc_html( $c['form'] !== '' ? $c['form'] : ( $c['pages'] ? implode( ', ', $c['pages'] ) : 'Whole site' ) ) ?></span>
                    <span class="as-ch-badge type"><?= esc_html( as_ch_type_label( (string) $c['type'] ) ) ?></span>
                    <?= as_ch_badge( $impact ) ?>
                </summary>
                <div class="as-ch-body">
                    <?php if ( $c['before'] !== '' || $c['after'] !== '' ): ?>
                    <div class="as-ch-ba">
                        <div><span class="k">Before</span><p><?= esc_html( $c['before'] !== '' ? $c['before'] : '—' ) ?></p></div>
                        <div><span class="k">After</span><p><?= esc_html( $c['after'] !== '' ? $c['after'] : '—' ) ?></p></div>
                    </div>
                    <?php endif; ?>
                    <?php if ( $c['details'] !== '' ): ?><p class="as-ch-det"><?= esc_html( $c['details'] ) ?></p><?php endif; ?>
                    <p class="as-ch-meta">
                        <?= $c['pages'] ? 'Pages: ' . esc_html( implode( ', ', $c['pages'] ) ) . ' · ' : '' ?>
                        Source: <?= esc_html( $c['source'] ) ?><?= $c['added_by'] ? ' · by ' . esc_html( $c['added_by'] ) : '' ?>
                    </p>
                    <div class="as-ch-rowactions">
                        <a class="button button-secondary" href="<?= esc_url( $cmp_url ) ?>#as-change-history">Compare before / after</a>
                        <button type="button" class="button as-ch-toggle-edit" aria-expanded="false" aria-controls="as-ch-edit-<?= esc_attr( $c['id'] ) ?>">Edit</button>
                        <form method="post" action="<?= esc_url( admin_url( 'admin-post.php' ) ) ?>" onsubmit="return confirm('Delete this change from the history?')">
                            <?php wp_nonce_field( 'as_ch_delete' ); ?>
                            <input type="hidden" name="action" value="as_ch_delete">
                            <input type="hidden" name="id" value="<?= esc_attr( $c['id'] ) ?>">
                            <input type="hidden" name="as_range" value="<?= esc_attr( $range['preset'] ) ?>">
                            <input type="hidden" name="as_page" value="<?= esc_attr( $page_f ) ?>">
                            <button class="button-link delete">Delete</button>
                        </form>
                    </div>
                    <?php as_ch_render_form( 'as-ch-edit-' . $c['id'], $c, $range, $page_f ); ?>
                </div>
            </details>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php
}

/** Add / edit form. Empty $c = add. */
function as_ch_render_form( string $id, array $c, array $range, string $page_f ): void {
    $is_edit = ! empty( $c['id'] );
    $forms   = [ '' => 'Whole site / a page', 'vehicle_quote' => 'Vehicle shipping quote form' ];
    ?>
    <form class="as-ch-form" id="<?= esc_attr( $id ) ?>" hidden method="post" action="<?= esc_url( admin_url( 'admin-post.php' ) ) ?>">
        <?php wp_nonce_field( 'as_ch_save' ); ?>
        <input type="hidden" name="action" value="as_ch_save">
        <?php if ( $is_edit ): ?><input type="hidden" name="id" value="<?= esc_attr( $c['id'] ) ?>"><?php endif; ?>
        <input type="hidden" name="as_range" value="<?= esc_attr( $range['preset'] ) ?>">
        <input type="hidden" name="as_from" value="<?= esc_attr( $range['from'] ) ?>">
        <input type="hidden" name="as_to" value="<?= esc_attr( $range['to'] ) ?>">
        <input type="hidden" name="as_page" value="<?= esc_attr( $page_f ) ?>">

        <div class="grid">
            <p><label for="<?= esc_attr( $id ) ?>-date">Date and time</label>
               <input type="datetime-local" id="<?= esc_attr( $id ) ?>-date" name="date" required
                      value="<?= esc_attr( $is_edit ? str_replace( ' ', 'T', substr( $c['date'], 0, 16 ) ) : current_time( 'Y-m-d\TH:i' ) ) ?>"></p>
            <p><label for="<?= esc_attr( $id ) ?>-type">Type</label>
               <select id="<?= esc_attr( $id ) ?>-type" name="type">
                   <?php foreach ( [ 'form' => 'Form', 'landing' => 'Landing page', 'website' => 'Website' ] as $k => $l ): ?>
                       <option value="<?= esc_attr( $k ) ?>" <?= selected( $c['type'] ?? 'form', $k, false ) ?>><?= esc_html( $l ) ?></option>
                   <?php endforeach; ?>
               </select></p>
            <p><label for="<?= esc_attr( $id ) ?>-form">Which form</label>
               <select id="<?= esc_attr( $id ) ?>-form" name="form">
                   <?php foreach ( $forms as $k => $l ): ?>
                       <option value="<?= esc_attr( $k ) ?>" <?= selected( $c['form'] ?? '', $k, false ) ?>><?= esc_html( $l ) ?></option>
                   <?php endforeach; ?>
               </select></p>
        </div>
        <p><label for="<?= esc_attr( $id ) ?>-title">Title</label>
           <input type="text" id="<?= esc_attr( $id ) ?>-title" name="title" required maxlength="200"
                  placeholder="Shortened the quote form to 3 steps" value="<?= esc_attr( $c['title'] ?? '' ) ?>"></p>
        <div class="grid two">
            <p><label for="<?= esc_attr( $id ) ?>-before">Before</label>
               <textarea id="<?= esc_attr( $id ) ?>-before" name="before" rows="2" placeholder="What it was"><?= esc_textarea( $c['before'] ?? '' ) ?></textarea></p>
            <p><label for="<?= esc_attr( $id ) ?>-after">After</label>
               <textarea id="<?= esc_attr( $id ) ?>-after" name="after" rows="2" placeholder="What it is now"><?= esc_textarea( $c['after'] ?? '' ) ?></textarea></p>
        </div>
        <p><label for="<?= esc_attr( $id ) ?>-details">Details</label>
           <textarea id="<?= esc_attr( $id ) ?>-details" name="details" rows="2" placeholder="Why, and anything else worth knowing"><?= esc_textarea( $c['details'] ?? '' ) ?></textarea></p>
        <p><label for="<?= esc_attr( $id ) ?>-pages">Pages <span class="hint">one path per line, e.g. /quote/</span></label>
           <textarea id="<?= esc_attr( $id ) ?>-pages" name="pages" rows="2"><?= esc_textarea( implode( "\n", (array) ( $c['pages'] ?? [] ) ) ) ?></textarea></p>
        <p class="submit">
            <button class="button button-primary"><?= $is_edit ? 'Save change' : 'Add change' ?></button>
            <button type="button" class="button as-ch-cancel">Cancel</button>
        </p>
    </form>
    <?php
}

/* ── Settings changes log themselves ──────────────────────────
   Every field on the Settings screen, named the way the screen names it.
   'secret' fields are recorded as changed without their values: an API key
   must never end up in a shared history that the dashboard also reads. */
function as_ch_settings_fields(): array {
    return [
        'as_ghl_api_key'         => [ 'GoHighLevel API key',       'secret'  ],
        'as_ghl_location_id'     => [ 'GoHighLevel location ID',   'secret'  ],
        'as_cf_move_type'        => [ 'Move Type field',           'mapping' ],
        'as_cf_pickup_date'      => [ 'Pickup Date field',         'mapping' ],
        'as_cf_from_city'        => [ 'From City field',           'mapping' ],
        'as_cf_to_city'          => [ 'To City field',             'mapping' ],
        'as_cf_vehicle_type'     => [ 'Vehicle Type field',        'mapping' ],
        'as_cf_vehicle_status'   => [ 'Vehicle Status field',      'mapping' ],
        'as_cf_vehicle_modified' => [ 'Vehicle Modified field',    'mapping' ],
        'as_cf_vehicle'          => [ 'Vehicle field',             'mapping' ],
        'as_cf_vehicle_year'     => [ 'Vehicle Year field',        'mapping' ],
        'as_cf_vehicle_make'     => [ 'Vehicle Make field',        'mapping' ],
        'as_cf_vehicle_model'    => [ 'Vehicle Model field',       'mapping' ],
        'as_cf_referral_source'  => [ 'How Did You Find Us field', 'mapping' ],
        'as_cf_is_dealer'        => [ 'Is Dealer field',           'mapping' ],
        'as_cf_utm_medium'       => [ 'UTM medium field',          'mapping' ],
        'as_cf_utm_campaign'     => [ 'UTM campaign field',        'mapping' ],
        'as_cf_utm_content'      => [ 'UTM content field',         'mapping' ],
        'as_cf_utm_keyword'      => [ 'UTM keyword field',         'mapping' ],
        'as_cf_utm_term'         => [ 'UTM term field',            'mapping' ],
        'as_cf_gclid'            => [ 'GCLID field',               'mapping' ],
        'as_cf_latest_form_date' => [ 'Latest Form Date field',    'mapping' ],
        'as_utm_folder_id'       => [ 'UTM folder',                'mapping' ],
    ];
}

/**
 * Compare the settings before and after a save and log what moved.
 *
 * One entry per field, except when several change at once — pasting a set of
 * field IDs would otherwise bury the history under a dozen near-identical
 * rows, so that becomes a single entry naming them. Returns how many entries
 * were written.
 */
function as_ch_log_settings_diff( array $before, array $after ): int {
    if ( ! function_exists( 'cb_log_change' ) ) return 0;

    $fields  = as_ch_settings_fields();
    $changed = [];
    foreach ( $fields as $opt => [ $label, $kind ] ) {
        $was = trim( (string) ( $before[ $opt ] ?? '' ) );
        $now = trim( (string) ( $after[ $opt ]  ?? '' ) );
        if ( $was === $now ) continue;
        $changed[] = [ 'label' => $label, 'kind' => $kind, 'was' => $was, 'now' => $now ];
    }
    if ( ! $changed ) return 0;

    /* A value worth showing, or a description when it must not be shown. */
    $show = function ( array $c, string $which ): string {
        $v = $c[ $which ];
        if ( $c['kind'] === 'secret' ) return $v === '' ? 'not set' : 'set (value not stored here)';
        return $v === '' ? 'not set' : $v;
    };

    try {
        if ( count( $changed ) > 3 ) {
            $names = implode( ', ', wp_list_pluck( $changed, 'label' ) );
            cb_log_change( [
                'date'    => current_time( 'Y-m-d H:i' ),
                'form'    => 'vehicle_quote',
                'type'    => 'form',
                'title'   => sprintf( 'Form settings: %d fields changed', count( $changed ) ),
                'before'  => '',
                'after'   => $names,
                'details' => 'Saved in WordPress admin (AutoShippers Forms settings). Values are not listed for a bulk edit.',
                'source'  => 'auto',
            ] );
            return 1;
        }
        foreach ( $changed as $c ) {
            cb_log_change( [
                'date'    => current_time( 'Y-m-d H:i' ),
                'form'    => 'vehicle_quote',
                'type'    => 'form',
                'title'   => 'Form settings: ' . $c['label'] . ' changed',
                'before'  => $show( $c, 'was' ),
                'after'   => $show( $c, 'now' ),
                'details' => 'Saved in WordPress admin (AutoShippers Forms settings).',
                'source'  => 'auto',
            ] );
        }
        return count( $changed );
    } catch ( \Throwable $e ) {
        return 0;   /* the history must never break a save */
    }
}
