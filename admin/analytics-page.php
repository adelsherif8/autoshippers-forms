<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/* ═══════════════════════════════════════════════════════════════
   ANALYTICS — funnel + per-day submissions + summary stats.
   Visual style copied 1:1 from sleep-apnea-ghl / contact-form-ghl;
   only the prefix, accent colour and step labels differ.
   ═══════════════════════════════════════════════════════════════ */

function as_analytics_resolve_range( $preset = '1m', $custom_from = '', $custom_to = '' ) {
    $today = current_time( 'Y-m-d' );
    $ranges = [
        'today'     => [ $today, $today, 'Today' ],
        'yesterday' => [ date( 'Y-m-d', strtotime( $today . ' -1 day' ) ), date( 'Y-m-d', strtotime( $today . ' -1 day' ) ), 'Yesterday' ],
        '1w'        => [ date( 'Y-m-d', strtotime( $today . ' -6 days' ) ),  $today, 'Last 7 days' ],
        '2w'        => [ date( 'Y-m-d', strtotime( $today . ' -13 days' ) ), $today, 'Last 14 days' ],
        '1m'        => [ date( 'Y-m-d', strtotime( $today . ' -29 days' ) ), $today, 'Last 30 days' ],
        '3m'        => [ date( 'Y-m-d', strtotime( $today . ' -89 days' ) ), $today, 'Last 90 days' ],
        '1y'        => [ date( 'Y-m-d', strtotime( $today . ' -364 days' ) ),$today, 'Last 12 months' ],
    ];
    if ( $preset === 'custom' && $custom_from && $custom_to ) {
        return [ 'from' => $custom_from, 'to' => $custom_to, 'label' => $custom_from . ' → ' . $custom_to, 'preset' => 'custom' ];
    }
    if ( ! isset( $ranges[ $preset ] ) ) $preset = '1m';
    $r = $ranges[ $preset ];
    return [ 'from' => $r[0], 'to' => $r[1], 'label' => $r[2], 'preset' => $preset ];
}

function as_render_analytics_tab() {
    $preset = sanitize_key( $_GET['as_range'] ?? '1m' );
    $from   = sanitize_text_field( $_GET['as_from'] ?? '' );
    $to     = sanitize_text_field( $_GET['as_to']   ?? '' );
    $page_f = esc_url_raw( $_GET['as_page'] ?? '' );
    $range  = as_analytics_resolve_range( $preset, $from, $to );

    /* Base URL that keeps the current range and page filter on every link. */
    $base_url = admin_url( 'admin.php?page=as-analytics' );
    foreach ( [ 'as_range' => $range['preset'], 'as_from' => $range['from'], 'as_to' => $range['to'], 'as_page' => $page_f ] as $k => $v ) {
        if ( $v !== '' ) $base_url = add_query_arg( $k, $v, $base_url );
    }

    /* Compare mode: one logged change, equal windows either side of it. */
    $cmp_id  = sanitize_text_field( $_GET['as_cmp'] ?? '' );
    $cmp_win = (int) ( $_GET['as_win'] ?? AS_CH_DEFAULT_WIN );
    if ( ! in_array( $cmp_win, AS_CH_WINDOWS, true ) ) $cmp_win = AS_CH_DEFAULT_WIN;
    $cmp = null;
    if ( $cmp_id !== '' && as_ch_available() ) {
        $change = as_ch_get( $cmp_id );
        if ( $change ) $cmp = as_ch_compare( $change, $cmp_win, $page_f );
    }
    ?>
    <div class="wrap as-analytics">
        <h2 style="margin-top:0;">Analytics <span style="font-size:13px;font-weight:400;color:#94a3b8;">— <?= esc_html( $range['label'] ) ?></span></h2>
        <p style="color:#64748b;font-size:13px;margin-top:-6px;">Conversion funnel + submission volume for the vehicle shipping quote form.</p>

        <!-- Range picker -->
        <div class="as-an-range-bar">
            <span>Date range</span>
            <?php
            $base = admin_url( 'admin.php?page=as-analytics' );
            if ( $page_f !== '' ) $base = add_query_arg( 'as_page', $page_f, $base );
            $presets = [ 'today'=>'Today','yesterday'=>'Yesterday','1w'=>'Last 7 days','2w'=>'Last 14 days','1m'=>'Last 30 days','3m'=>'Last 90 days','1y'=>'Last 12 months' ];
            foreach ( $presets as $pk => $pl ):
                $active = ( $range['preset'] === $pk );
                $url    = add_query_arg( 'as_range', $pk, $base );
            ?>
            <a href="<?= esc_url( $url ) ?>" class="<?= $active ? 'active' : '' ?>"<?= $active ? ' aria-current="true"' : '' ?>><?= esc_html( $pl ) ?></a>
            <?php endforeach; ?>

            <form method="get" action="<?= esc_url( admin_url( 'admin.php' ) ) ?>" class="as-an-custom <?= $range['preset'] === 'custom' ? 'active' : '' ?>">
                <input type="hidden" name="page" value="as-analytics">
                <input type="hidden" name="as_range" value="custom">
                <?php if ( $page_f !== '' ): ?><input type="hidden" name="as_page" value="<?= esc_attr( $page_f ) ?>"><?php endif; ?>
                <label for="as-from">From</label>
                <input type="date" id="as-from" name="as_from" value="<?= esc_attr( $range['from'] ) ?>" max="<?= esc_attr( current_time( 'Y-m-d' ) ) ?>" required>
                <label for="as-to">To</label>
                <input type="date" id="as-to" name="as_to" value="<?= esc_attr( $range['to'] ) ?>" max="<?= esc_attr( current_time( 'Y-m-d' ) ) ?>" required>
                <button class="button button-small">Apply</button>
            </form>
        </div>

        <!-- Landing page filter -->
        <?php
        global $wpdb;
        $ev_table_early = $wpdb->prefix . 'as_events';
        $tracked_pages  = [];
        if ( $wpdb->get_var( "SHOW TABLES LIKE '{$ev_table_early}'" ) === $ev_table_early ) {
            $tracked_pages = $wpdb->get_col( $wpdb->prepare(
                "SELECT DISTINCT page_url FROM {$ev_table_early} WHERE page_url<>'' AND event_type<>'call' AND DATE(created_at) BETWEEN %s AND %s ORDER BY page_url",
                $range['from'], $range['to']
            ) ) ?: [];
        }
        ?>
        <form method="get" action="<?= esc_url( admin_url( 'admin.php' ) ) ?>" class="as-an-page-bar">
            <input type="hidden" name="page" value="as-analytics">
            <input type="hidden" name="as_range" value="<?= esc_attr( $range['preset'] ) ?>">
            <span>Landing page</span>
            <select name="as_page" onchange="this.form.submit()">
                <option value="">All pages</option>
                <?php foreach ( $tracked_pages as $tp ): ?>
                    <option value="<?= esc_attr( $tp ) ?>" <?= $page_f === $tp ? 'selected' : '' ?>><?= esc_html( $tp ) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ( empty( $tracked_pages ) ): ?>
                <em style="font-size:11px;color:#9ca3af;">No tracked pages yet — pages appear after the first visit is recorded.</em>
            <?php endif; ?>
        </form>
        <style>
        .as-an-range-bar{display:flex;align-items:center;gap:5px;flex-wrap:wrap;margin:16px 0 22px;font-size:12px;}
        .as-an-range-bar > span:first-child{font-size:11px;font-weight:700;color:#9ca3af;text-transform:uppercase;letter-spacing:.06em;margin-right:8px;}
        .as-an-range-bar a{font-size:11.5px;padding:5px 11px;border-radius:14px;color:#475569;border:1px solid #e5e7eb;background:#fff;text-decoration:none;font-weight:500;transition:all .12s;}
        .as-an-range-bar a:hover{background:#f8fafc;border-color:#cbd5e1;color:#1d2327;}
        .as-an-range-bar a.active{background:#ee7a00;color:#fff;border-color:#ee7a00;font-weight:600;}
        .as-an-page-bar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin:-8px 0 22px;font-size:12px;}
        .as-an-page-bar > span:first-of-type{font-size:11px;font-weight:700;color:#9ca3af;text-transform:uppercase;letter-spacing:.06em;margin-right:8px;}
        .as-an-page-bar select{font-size:12px;min-width:280px;max-width:520px;height:30px;border:1px solid #e5e7eb;border-radius:8px;padding:0 8px;color:#475569;}
        .as-an-card{background:#fff;border:1px solid #e8eaed;border-radius:12px;padding:22px 24px;margin-bottom:18px;box-shadow:0 1px 4px rgba(0,0,0,.06);}
        .as-an-grid{display:grid;grid-template-columns:1fr 1fr 1fr 1fr;gap:12px;margin-bottom:18px;}
        .as-an-tile{background:#f8fafc;border-radius:10px;padding:16px;text-align:center;}
        .as-an-tile .num{font-size:26px;font-weight:700;color:#1d2327;line-height:1;}
        .as-an-tile .lbl{font-size:10px;font-weight:600;color:#9ca3af;margin-top:6px;text-transform:uppercase;letter-spacing:.07em;}
        .as-an-tile.hi .num{color:#ee7a00;}
        .as-src-row{display:flex;align-items:center;gap:10px;margin-bottom:8px;}
        .as-src-row .lbl{width:340px;flex-shrink:0;font-size:12.5px;color:#374151;line-height:1.4;}
        .as-src-row .lbl small{display:block;font-size:11px;color:#9ca3af;margin-top:1px;}
        .as-src-row .lbl small .lost{color:#dc2626;font-weight:600;}
        .as-src-row .lbl .worst{display:inline-block;margin-left:6px;padding:1px 6px;border-radius:999px;background:#fee2e2;color:#b91c1c;font-size:9.5px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;vertical-align:1px;}
        .as-src-row .pct{font-size:12px;font-weight:600;color:#64748b;width:52px;text-align:right;flex-shrink:0;}
        .as-src-row.is-zero .pct{color:#cbd5e1;}
        .as-src-row .bar{flex:1;background:#f3f4f6;border-radius:6px;height:10px;overflow:hidden;}
        .as-src-row .fill{height:100%;border-radius:6px;background:#ee7a00;transition:width .3s;}
        .as-src-row .cnt{font-size:13px;font-weight:600;color:#1d2327;width:36px;text-align:right;flex-shrink:0;}
        .as-src-row.is-zero .lbl,.as-src-row.is-zero .cnt{color:#cbd5e1;}
        .as-src-row.is-zero .fill{opacity:.15;}
        .as-bar-chart{display:flex;align-items:flex-end;gap:2px;height:80px;margin-top:8px;}
        .as-bar-col{flex:1;height:100%;display:flex;flex-direction:column;justify-content:flex-end;min-width:0;}
        .as-bar-col .b{width:100%;background:#ee7a00;border-radius:3px 3px 0 0;min-height:4px;}
        .as-bar-col.zero .b{background:#e5e7eb;}

        /* ── Custom range ── */
        .as-an-custom{display:flex;align-items:center;gap:6px;margin-left:4px;padding:3px 8px;border:1px solid #e5e7eb;border-radius:14px;background:#fff;}
        .as-an-custom.active{border-color:#ee7a00;box-shadow:0 0 0 1px #ee7a00 inset;}
        .as-an-custom label{font-size:11px;color:#9ca3af;font-weight:600;}
        .as-an-custom input[type=date]{font-size:11.5px;height:26px;border:1px solid #e5e7eb;border-radius:8px;padding:0 6px;color:#475569;}
        .as-an-custom .button{height:26px;line-height:24px;font-size:11.5px;}

        /* ── Change markers on the daily chart ── */
        .as-bar-col{position:relative;}
        .as-ch-mark{position:absolute;top:-4px;bottom:0;left:50%;width:2px;margin-left:-1px;background:#6366f1;border-radius:2px;}
        .as-ch-mark:before{content:"";position:absolute;top:-3px;left:-2px;width:6px;height:6px;border-radius:50%;background:#6366f1;}
        .as-ch-mark.inline{position:static;display:inline-block;width:2px;height:10px;margin:0 4px -1px;}
        .as-ch-legend{font-size:10.5px;color:#9ca3af;margin:8px 0 0;display:flex;align-items:center;gap:4px;flex-wrap:wrap;}
        .as-ch-legend .sw{display:inline-block;width:10px;height:10px;border-radius:3px;background:#cbd5e1;}
        .as-ch-legend .sw.before{background:#94a3b8;} .as-ch-legend .sw.after{background:#ee7a00;} .as-ch-legend .sw.day{background:#6366f1;}
        .as-bar-col.win-before .b{background:#94a3b8;}
        .as-bar-col.win-after  .b{background:#ee7a00;}
        .as-bar-col.win-day    .b{background:#6366f1;opacity:.45;}

        /* ── Change history ── */
        .as-ch-head{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;}
        .as-ch-list{margin-top:14px;border-top:1px solid #f1f5f9;}
        .as-ch-row{border-bottom:1px solid #f1f5f9;}
        .as-ch-row.is-comparing{background:#fff7ed;border-left:3px solid #ee7a00;}
        .as-ch-row > summary{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 8px;cursor:pointer;font-size:12.5px;list-style:none;}
        .as-ch-row > summary::-webkit-details-marker{display:none;}
        .as-ch-row > summary:before{content:"▸";color:#9ca3af;font-size:10px;width:10px;flex-shrink:0;}
        .as-ch-row[open] > summary:before{content:"▾";}
        .as-ch-row > summary:hover{background:#f8fafc;}
        .as-ch-row > summary:focus-visible{outline:2px solid #ee7a00;outline-offset:-2px;}
        .as-ch-row .date{color:#64748b;width:86px;flex-shrink:0;}
        .as-ch-row .title{font-weight:600;color:#1d2327;flex:1;min-width:180px;}
        .as-ch-row .where{color:#9ca3af;font-size:11px;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
        .as-ch-badge{display:inline-block;padding:2px 8px;border-radius:999px;font-size:10px;font-weight:700;letter-spacing:.03em;background:#f1f5f9;color:#475569;white-space:nowrap;}
        .as-ch-badge.type{background:#eef2ff;color:#4338ca;}
        .as-ch-badge.tone-good{background:#dcfce7;color:#15803d;}
        .as-ch-badge.tone-bad{background:#fee2e2;color:#b91c1c;}
        .as-ch-badge.tone-flat{background:#f1f5f9;color:#475569;}
        .as-ch-badge.tone-muted{background:#f8fafc;color:#94a3b8;}
        .as-ch-body{padding:4px 8px 16px 28px;font-size:12.5px;color:#374151;}
        .as-ch-ba{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-bottom:10px;}
        .as-ch-ba .k{display:block;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:#9ca3af;margin-bottom:2px;}
        .as-ch-ba p{margin:0;white-space:pre-wrap;}
        .as-ch-det{margin:0 0 8px;color:#475569;white-space:pre-wrap;}
        .as-ch-meta{margin:0 0 10px;font-size:11px;color:#9ca3af;}
        .as-ch-rowactions{display:flex;align-items:center;gap:8px;flex-wrap:wrap;}
        .as-ch-rowactions form{display:inline;}
        .as-ch-rowactions .delete{color:#b91c1c;}
        .as-ch-warn{background:#fffbeb;border:1px solid #fde68a;color:#92400e;border-radius:8px;padding:9px 12px;font-size:12px;margin:12px 0;}

        /* ── Add / edit form ── */
        .as-ch-form{background:#f8fafc;border:1px solid #e5e7eb;border-radius:10px;padding:14px 16px;margin:12px 0;}
        .as-ch-form .grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;}
        .as-ch-form .grid.two{grid-template-columns:1fr 1fr;}
        .as-ch-form p{margin:0 0 10px;}
        .as-ch-form label{display:block;font-size:11px;font-weight:700;color:#475569;text-transform:uppercase;letter-spacing:.05em;margin-bottom:3px;}
        .as-ch-form label .hint{text-transform:none;letter-spacing:0;font-weight:400;color:#9ca3af;}
        .as-ch-form input[type=text],.as-ch-form input[type=date],.as-ch-form input[type=datetime-local],.as-ch-form select,.as-ch-form textarea{width:100%;font-size:12.5px;border:1px solid #d1d5db;border-radius:7px;padding:5px 8px;}
        .as-ch-form .submit{margin:4px 0 0;display:flex;gap:8px;}

        /* ── Compare panel ── */
        .as-ch-compare{border-color:#fed7aa;}
        .as-ch-cmp-head{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;margin-bottom:12px;}
        .as-ch-cmp-title{font-size:15px;font-weight:700;color:#ee7a00;}
        .as-ch-cmp-sub{font-size:11.5px;color:#9ca3af;max-width:620px;line-height:1.6;}
        .as-ch-cmp-actions{display:flex;align-items:center;gap:8px;}
        .as-ch-winpick{display:inline-flex;gap:3px;}
        .as-ch-winpick a{font-size:11.5px;padding:4px 9px;border-radius:12px;border:1px solid #e5e7eb;color:#475569;text-decoration:none;background:#fff;}
        .as-ch-winpick a.active{background:#ee7a00;border-color:#ee7a00;color:#fff;font-weight:600;}
        .as-ch-verdict{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;border-radius:9px;padding:10px 14px;font-size:13px;margin-bottom:12px;}
        .as-ch-verdict strong{font-size:14px;}
        .as-ch-verdict span{font-size:12px;opacity:.85;}
        .as-ch-verdict.tone-good{background:#dcfce7;color:#14532d;}
        .as-ch-verdict.tone-bad{background:#fee2e2;color:#7f1d1d;}
        .as-ch-verdict.tone-flat{background:#f1f5f9;color:#334155;}
        .as-ch-verdict.tone-muted{background:#f8fafc;color:#64748b;}
        .as-ch-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:16px;}
        .as-ch-stat{background:#f8fafc;border-radius:10px;padding:12px 14px;}
        .as-ch-stat .lbl{font-size:10px;font-weight:700;color:#9ca3af;text-transform:uppercase;letter-spacing:.06em;}
        .as-ch-stat .nums{display:flex;align-items:baseline;gap:6px;margin-top:6px;}
        .as-ch-stat .b{font-size:15px;color:#94a3b8;font-weight:600;}
        .as-ch-stat .arrow{color:#cbd5e1;font-size:11px;}
        .as-ch-stat .a{font-size:21px;font-weight:700;color:#1d2327;}
        .as-ch-stat .delta{font-size:11px;font-weight:600;margin-top:3px;}
        .as-ch-stat .delta.tone-good{color:#15803d;} .as-ch-stat .delta.tone-bad{color:#b91c1c;} .as-ch-stat .delta.tone-flat{color:#94a3b8;}
        .as-ch-funnel{width:100%;border-collapse:collapse;font-size:12.5px;}
        .as-ch-funnel th,.as-ch-funnel td{text-align:right;padding:7px 10px;border-bottom:1px solid #f1f5f9;}
        .as-ch-funnel thead th{font-size:10px;text-transform:uppercase;letter-spacing:.06em;color:#9ca3af;}
        .as-ch-funnel thead th:first-child{text-align:left;}
        .as-ch-funnel th[scope=row]{text-align:left;font-weight:500;color:#374151;}
        .as-ch-funnel td.tone-good{color:#15803d;font-weight:600;} .as-ch-funnel td.tone-bad{color:#b91c1c;font-weight:600;} .as-ch-funnel td.tone-flat{color:#94a3b8;}
        .as-ch-caveat{font-size:11px;color:#9ca3af;margin:12px 0 0;line-height:1.6;}

        /* ── Phone ── */
        @media (max-width:782px){
          .as-an-grid{grid-template-columns:1fr 1fr;}
          .as-an-custom{width:100%;flex-wrap:wrap;border-radius:10px;}
          .as-an-custom input[type=date]{flex:1;min-width:120px;}
          .as-src-row{flex-wrap:wrap;}
          .as-src-row .lbl{width:100%;}
          .as-ch-stats{grid-template-columns:1fr 1fr;}
          .as-ch-ba,.as-ch-form .grid,.as-ch-form .grid.two{grid-template-columns:1fr;}
          .as-ch-row > summary{gap:6px;}
          .as-ch-row .date{width:auto;}
          .as-ch-row .where{max-width:100%;}
          .as-ch-body{padding-left:12px;}
          .as-ch-cmp-actions{width:100%;justify-content:space-between;}
          .as-ch-funnel th,.as-ch-funnel td{padding:6px 4px;}
          .as-an-page-bar select{min-width:0;width:100%;}
        }
        </style>

        <script>
        /* Show / hide the add and edit forms. Progressive: the forms are plain
           POST forms, the button only toggles [hidden]. */
        ( function () {
            document.addEventListener( 'click', function ( e ) {
                var t = e.target.closest( '.as-ch-toggle-add, .as-ch-toggle-edit' );
                if ( t ) {
                    var f = document.getElementById( t.getAttribute( 'aria-controls' ) );
                    if ( ! f ) return;
                    var open = f.hasAttribute( 'hidden' );
                    f.toggleAttribute( 'hidden', ! open );
                    t.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
                    /* the first fields are hidden (nonce, action): focus the first real one */
                    if ( open ) {
                        var i = f.querySelector( 'input:not([type="hidden"]), select, textarea' );
                        if ( i ) i.focus();
                    }
                    return;
                }
                var c = e.target.closest( '.as-ch-cancel' );
                if ( c ) {
                    var form = c.closest( '.as-ch-form' );
                    if ( ! form ) return;
                    form.setAttribute( 'hidden', '' );
                    var btn = document.querySelector( '[aria-controls="' + form.id + '"]' );
                    if ( btn ) { btn.setAttribute( 'aria-expanded', 'false' ); btn.focus(); }
                }
            } );
        } )();
        </script>

        <?php
        $ev_table  = $wpdb->prefix . 'as_events';
        $en_table  = $wpdb->prefix . 'as_entries';
        $ev_exists = $wpdb->get_var( "SHOW TABLES LIKE '{$ev_table}'" ) === $ev_table;
        $an_from   = $range['from'];
        $an_to     = $range['to'];
        $an_where  = $wpdb->prepare( 'DATE(created_at) BETWEEN %s AND %s', $an_from, $an_to );
        /* Event queries additionally honour the landing-page filter. Entries have
           no page dimension, so a filtered "Submitted" falls back to unique
           sessions that fired 'complete' on that page. */
        $ev_where  = $an_where . ( $page_f !== '' ? $wpdb->prepare( ' AND page_url=%s', $page_f ) : '' );

        $metrics = as_an_metrics( $an_from, $an_to, $page_f );

        // Actual submitted entries (source of truth for "completed")
        $entries_cnt = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$en_table} WHERE {$an_where}" );
        $entries_all = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$en_table}" );
        $entries_ok  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$en_table} WHERE ghl_status='sent' AND {$an_where}" );
        $entries_err = $entries_cnt - $entries_ok;

        // Funnel counts (unique sessions)
        $views    = 0; $starts = 0; $completes = 0;
        $step_cnts = [];
        if ( $ev_exists ) {
            $views     = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT session_id) FROM {$ev_table} WHERE event_type='view'  AND {$ev_where}" );
            $starts    = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT session_id) FROM {$ev_table} WHERE event_type='start' AND {$ev_where}" );
            $completes = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT session_id) FROM {$ev_table} WHERE event_type='complete' AND {$ev_where}" );
            $rows      = $wpdb->get_results( "SELECT step_key, COUNT(DISTINCT session_id) AS cnt FROM {$ev_table} WHERE event_type='step' AND {$ev_where} AND step_key<>'' GROUP BY step_key", ARRAY_A );
            foreach ( $rows as $r ) $step_cnts[ $r['step_key'] ] = (int) $r['cnt'];
        }

        /* Submitted: entries table site-wide; complete events when a single
           landing page is selected. */
        $submitted = $page_f !== '' ? $completes : $entries_cnt;

        // Canonical question order + friendly labels
        $canon = [
            'shipping' => 'Shipping details (route & date)',
            'vehicle'  => 'Vehicle details (type & status)',
            'contact'  => 'Contact form reached',
        ];
        $conv = $views > 0 ? round( $submitted / $views * 100 ) : 0;

        /* Daily submissions. In compare mode the chart spans both windows so
           the two can be seen against each other. */
        $chart_from = $cmp ? $cmp['windows']['before'][0] : $an_from;
        $chart_to   = $cmp ? $cmp['windows']['after'][1]  : $an_to;
        $daily_filled = as_an_daily( $chart_from, $chart_to, $page_f );
        $daily_max    = max( 1, max( array_column( $daily_filled, 'cnt' ) ) );

        /* A marker on every day something changed, titled with what it was. */
        $marks = [];
        foreach ( as_ch_list( [ 'from' => $chart_from, 'to' => $chart_to ] ) as $c ) {
            $d = substr( (string) $c['date'], 0, 10 );
            $marks[ $d ][] = $c['title'];
        }
        ?>

        <?php if ( ! $ev_exists ): ?>
        <div class="as-an-card" style="background:#fffbeb;border-color:#fde68a;color:#92400e;">
            ⏳ Analytics event tracking table is being set up. Data will appear here after the first form view is recorded.
        </div>
        <?php else: ?>

        <?php if ( $cmp ) { as_ch_render_compare( $cmp, $base_url ); } else { ?>

        <!-- Summary tiles -->
        <div class="as-an-grid">
            <div class="as-an-tile"><div class="num"><?= $views ?></div><div class="lbl">Unique visitors</div></div>
            <div class="as-an-tile"><div class="num"><?= $starts ?></div><div class="lbl">Started the form</div></div>
            <div class="as-an-tile hi"><div class="num"><?= $submitted ?></div><div class="lbl">Submitted</div></div>
            <div class="as-an-tile"><div class="num"><?= $conv ?>%</div><div class="lbl">Views → submit</div></div>
        </div>

        <!-- Funnel -->
        <div class="as-an-card">
            <div style="font-size:15px;font-weight:700;color:#ee7a00;margin-bottom:3px;">Funnel — Vehicle Shipping Quote</div>
            <div style="font-size:11.5px;color:#9ca3af;margin-bottom:16px;">How each visitor moves from reaching the page to submitting the form. <?= esc_html( $range['label'] ) ?>.<?= $page_f !== '' ? ' Filtered to ' . esc_html( $page_f ) . '.' : '' ?></div>
            <?php
            $funnel_rows = [
                [ 'lbl' => 'Reached the vehicle shipping quote page', 'cnt' => $views ],
                [ 'lbl' => 'Started the form (first interaction)',   'cnt' => $starts ],
            ];
            foreach ( $canon as $key => $lbl ) {
                $funnel_rows[] = [ 'lbl' => $lbl, 'cnt' => $step_cnts[ $key ] ?? 0 ];
            }
            $funnel_rows[] = [ 'lbl' => 'Submitted form (became a lead)', 'cnt' => $submitted ];
            $fmax = max( 1, max( array_column( $funnel_rows, 'cnt' ) ) );

            /* Step-to-step conversion: what share of the previous step carried on,
               and how many were lost there. The biggest loss is flagged, since
               that is the step worth rewriting. */
            $top   = (int) ( $funnel_rows[0]['cnt'] ?? 0 );
            $worst = -1; $worst_lost = 0;
            foreach ( $funnel_rows as $i => $row ) {
                $cnt  = (int) $row['cnt'];
                $prev = $i === 0 ? $cnt : (int) $funnel_rows[ $i - 1 ]['cnt'];
                $funnel_rows[ $i ]['of_prev'] = $prev > 0 ? round( $cnt / $prev * 100 ) : 0;
                $funnel_rows[ $i ]['of_top']  = $top  > 0 ? round( $cnt / $top  * 100 ) : 0;
                $funnel_rows[ $i ]['lost']    = $i === 0 ? 0 : max( 0, $prev - $cnt );
                if ( $i > 0 && $funnel_rows[ $i ]['lost'] > $worst_lost ) {
                    $worst_lost = $funnel_rows[ $i ]['lost'];
                    $worst      = $i;
                }
            }

            foreach ( $funnel_rows as $i => $row ):
                $cnt  = (int) $row['cnt'];
                $pct  = round( $cnt / $fmax * 100 );
                $zero = $cnt === 0;
            ?>
            <div class="as-src-row <?= $zero ? 'is-zero' : '' ?>">
                <span class="lbl">
                    <?= esc_html( $row['lbl'] ) ?>
                    <?php if ( $i === $worst ): ?><span class="worst">biggest drop-off</span><?php endif; ?>
                    <?php if ( $i > 0 ): ?>
                        <small>
                            <?= (int) $row['of_prev'] ?>% carried on from the step above<?php
                            if ( $row['lost'] > 0 ) : ?> · <span class="lost">&minus;<?= (int) $row['lost'] ?> left here</span><?php endif; ?>
                        </small>
                    <?php endif; ?>
                </span>
                <div class="bar"><div class="fill" style="width:<?= max( $pct, 2 ) ?>%;"></div></div>
                <span class="cnt"><?= $cnt ?></span>
                <span class="pct"><?= (int) $row['of_top'] ?>%</span>
            </div>
            <?php endforeach; ?>
            <div style="font-size:11px;color:#9ca3af;margin-top:10px;">
                The right-hand figure is the share of everyone who reached the page. The grey line under each step is how many of the previous step carried on.
            </div>
        </div>

        <?php } /* end normal (non-compare) tiles + funnel */ ?>

        <!-- Daily submissions -->
        <div class="as-an-card">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:14px;gap:20px;">
                <div>
                    <div style="font-size:15px;font-weight:700;color:#1d2327;">Daily Submissions</div>
                    <div style="font-size:11.5px;color:#9ca3af;">
                        <?= $page_f !== '' ? 'Completions on this landing page per day' : 'Form submissions per day' ?> ·
                        <?= $cmp ? esc_html( $chart_from . ' → ' . $chart_to . ' (both comparison windows)' ) : esc_html( $range['label'] ) ?>
                    </div>
                </div>
                <div style="display:flex;gap:20px;">
                    <div style="text-align:right;"><div style="font-size:24px;font-weight:700;color:#ee7a00;line-height:1;"><?= $submitted ?></div><div style="font-size:10px;color:#9ca3af;text-transform:uppercase;letter-spacing:.06em;margin-top:5px;font-weight:600;">Total</div></div>
                    <div style="text-align:right;"><div style="font-size:24px;font-weight:700;color:#1d2327;line-height:1;"><?= (int) $daily_max ?></div><div style="font-size:10px;color:#9ca3af;text-transform:uppercase;letter-spacing:.06em;margin-top:5px;font-weight:600;">Peak day</div></div>
                </div>
            </div>
            <div class="as-bar-chart">
            <?php foreach ( $daily_filled as $d ):
                $side = '';
                if ( $cmp ) {
                    if ( $d['date'] >= $cmp['windows']['before'][0] && $d['date'] <= $cmp['windows']['before'][1] ) $side = 'win-before';
                    elseif ( $d['date'] >= $cmp['windows']['after'][0] && $d['date'] <= $cmp['windows']['after'][1] ) $side = 'win-after';
                    elseif ( $d['date'] === $cmp['windows']['change_day'] ) $side = 'win-day';
                }
                $mark  = $marks[ $d['date'] ] ?? [];
                $title = $d['day'] . ': ' . $d['cnt'] . ( $mark ? ' — ' . implode( '; ', $mark ) : '' );
            ?>
                <div class="as-bar-col <?= $d['cnt'] === 0 ? 'zero' : '' ?> <?= esc_attr( $side ) ?>" title="<?= esc_attr( $title ) ?>">
                    <?php if ( $mark ): ?>
                        <span class="as-ch-mark" title="<?= esc_attr( $d['day'] . ' — ' . implode( '; ', $mark ) ) ?>" aria-hidden="true"></span>
                    <?php endif; ?>
                    <div class="b" style="height:<?= $d['cnt'] > 0 ? round( $d['cnt'] / $daily_max * 100 ) : 4 ?>%;"></div>
                </div>
            <?php endforeach; ?>
            </div>
            <?php if ( $marks && ! $cmp ): ?>
                <p class="as-ch-legend"><span class="as-ch-mark inline" aria-hidden="true"></span> a logged change — hover a marker for its title</p>
            <?php elseif ( $cmp ): ?>
                <p class="as-ch-legend"><span class="sw before"></span> before &nbsp; <span class="sw day"></span> change day (not counted) &nbsp; <span class="sw after"></span> after</p>
            <?php endif; ?>
            <div style="display:flex;justify-content:space-between;font-size:10px;color:#9ca3af;margin-top:6px;">
                <span><?= esc_html( $daily_filled[0]['day'] ) ?></span>
                <span><?= esc_html( $daily_filled[ count( $daily_filled ) - 1 ]['day'] ) ?></span>
            </div>
        </div>

        <?php as_ch_render_section( $range, $page_f, $base_url, $cmp_id ); ?>

        <!-- GHL send health -->
        <?php $ok_pct = $entries_cnt > 0 ? round( $entries_ok / $entries_cnt * 100 ) : 100; ?>
        <div class="as-an-card">
            <div style="font-size:15px;font-weight:700;color:#1d2327;margin-bottom:3px;">GHL Send Health</div>
            <div style="font-size:11.5px;color:#9ca3af;margin-bottom:14px;">Percentage of submissions that reached GoHighLevel successfully. <?= esc_html( $range['label'] ) ?>.<?= $page_f !== '' ? ' Covers all pages — sends are not split by landing page.' : '' ?></div>
            <div style="display:flex;align-items:center;gap:24px;">
                <div style="position:relative;width:72px;height:72px;flex-shrink:0;">
                    <svg viewBox="0 0 36 36" style="width:72px;height:72px;transform:rotate(-90deg);">
                        <circle cx="18" cy="18" r="15.9" fill="none" stroke="#f3f4f6" stroke-width="3.5"/>
                        <circle cx="18" cy="18" r="15.9" fill="none" stroke="<?= $ok_pct>=90?'#16a34a':($ok_pct>=70?'#f59e0b':'#dc2626') ?>" stroke-width="3.5" stroke-dasharray="<?= $ok_pct ?> 100" stroke-linecap="round"/>
                    </svg>
                    <div style="position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:14px;font-weight:700;color:<?= $ok_pct>=90?'#16a34a':($ok_pct>=70?'#f59e0b':'#dc2626') ?>;"><?= $ok_pct ?>%</div>
                </div>
                <div style="display:flex;flex-direction:column;gap:6px;">
                    <div style="font-size:13px;color:#374151;">✓ <strong><?= $entries_ok ?></strong> sent successfully</div>
                    <div style="font-size:13px;color:#374151;">✗ <strong><?= $entries_err ?></strong> failed</div>
                    <div style="font-size:11px;color:#9ca3af;">All time: <?= $entries_all ?> submissions</div>
                </div>
            </div>
        </div>

        <?php endif; ?>
    </div>
    <?php
}
