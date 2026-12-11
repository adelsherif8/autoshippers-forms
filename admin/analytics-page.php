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
        try {
            $change = as_ch_get( $cmp_id );
            if ( $change ) $cmp = as_ch_compare( $change, $cmp_win, $page_f );
        } catch ( \Throwable $e ) { $cmp = null; }   /* a bad compare falls back to the normal range */
    }
    ?>
    <div class="wrap as-analytics">
        <h2 style="margin-top:0;">Analytics <span style="font-size:13px;font-weight:400;color:#94a3b8;">— <?= esc_html( $range['label'] ) ?></span></h2>
        <p class="as-sub">Conversion funnel and submission volume for the vehicle shipping quote form.</p>

        <div class="as-toolbar">
            <div class="as-toolbar-row">
                <span class="as-toolbar-key" id="as-range-label">Range</span>
                <div class="as-chips" role="group" aria-labelledby="as-range-label">
                <?php
                $base = admin_url( 'admin.php?page=as-analytics' );
                if ( $page_f !== '' ) $base = add_query_arg( 'as_page', $page_f, $base );
                $presets = [ 'today'=>'Today','yesterday'=>'Yesterday','1w'=>'7 days','2w'=>'14 days','1m'=>'30 days','3m'=>'90 days','1y'=>'12 months' ];
                foreach ( $presets as $pk => $pl ):
                    $active = ( $range['preset'] === $pk );
                ?>
                    <a href="<?= esc_url( add_query_arg( 'as_range', $pk, $base ) ) ?>" class="<?= $active ? 'active' : '' ?>"<?= $active ? ' aria-current="true"' : '' ?>><?= esc_html( $pl ) ?></a>
                <?php endforeach; ?>
                </div>

                <form method="get" action="<?= esc_url( admin_url( 'admin.php' ) ) ?>" class="as-custom <?= $range['preset'] === 'custom' ? 'active' : '' ?>">
                    <input type="hidden" name="page" value="as-analytics">
                    <input type="hidden" name="as_range" value="custom">
                    <?php if ( $page_f !== '' ): ?><input type="hidden" name="as_page" value="<?= esc_attr( $page_f ) ?>"><?php endif; ?>
                    <label for="as-from">From</label>
                    <input type="date" id="as-from" name="as_from" value="<?= esc_attr( $range['from'] ) ?>" max="<?= esc_attr( current_time( 'Y-m-d' ) ) ?>" required>
                    <label for="as-to">to</label>
                    <input type="date" id="as-to" name="as_to" value="<?= esc_attr( $range['to'] ) ?>" max="<?= esc_attr( current_time( 'Y-m-d' ) ) ?>" required>
                    <button class="button button-small">Apply</button>
                </form>
            </div>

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
            <div class="as-toolbar-row">
                <label class="as-toolbar-key" for="as-page-filter">Page</label>
                <form method="get" action="<?= esc_url( admin_url( 'admin.php' ) ) ?>" class="as-pagefilter">
                    <input type="hidden" name="page" value="as-analytics">
                    <input type="hidden" name="as_range" value="<?= esc_attr( $range['preset'] ) ?>">
                    <input type="hidden" name="as_from" value="<?= esc_attr( $range['from'] ) ?>">
                    <input type="hidden" name="as_to" value="<?= esc_attr( $range['to'] ) ?>">
                    <select name="as_page" id="as-page-filter" onchange="this.form.submit()">
                        <option value="">All pages</option>
                        <?php foreach ( $tracked_pages as $tp ): ?>
                            <option value="<?= esc_attr( $tp ) ?>" <?= $page_f === $tp ? 'selected' : '' ?>><?= esc_html( $tp ) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ( empty( $tracked_pages ) ): ?>
                        <em class="as-hint">No tracked pages yet — they appear after the first visit is recorded.</em>
                    <?php endif; ?>
                </form>
            </div>
        </div>

        <style>
        /* ── Analytics screen ──────────────────────────────────────
           Tokens first, then components. One accent (orange) for the
           form's own numbers; green/amber/red only ever mean health. */
        .as-analytics{
          --ink:#111827; --ink-2:#4b5563; --ink-3:#9ca3af;
          --line:#e8eaed; --line-2:#f1f5f9; --surface:#fff; --surface-2:#f8fafc;
          --accent:#ee7a00; --accent-soft:#fff3e6;
          --good:#15803d; --warn:#b45309; --bad:#b91c1c;
          --mark:#6366f1;
          --r:12px;
          max-width:1180px;
        }
        .as-analytics h2{margin:0 0 2px;}
        .as-analytics .as-sub{color:var(--ink-3);font-size:13px;margin:0 0 18px;}

        /* Toolbar */
        .as-toolbar{background:var(--surface);border:1px solid var(--line);border-radius:var(--r);
                    padding:10px 14px;margin-bottom:16px;display:flex;flex-direction:column;gap:8px;}
        .as-toolbar-row{display:flex;align-items:center;gap:10px;flex-wrap:wrap;}
        .as-toolbar-key{font-size:10.5px;font-weight:700;color:var(--ink-3);text-transform:uppercase;
                        letter-spacing:.07em;width:46px;flex-shrink:0;}
        .as-chips{display:flex;gap:4px;flex-wrap:wrap;}
        .as-chips a{font-size:12px;padding:5px 11px;border-radius:8px;color:var(--ink-2);text-decoration:none;
                    font-weight:500;border:1px solid transparent;}
        .as-chips a:hover{background:var(--surface-2);color:var(--ink);}
        .as-chips a.active{background:var(--accent);color:#fff;font-weight:600;}
        .as-chips a:focus-visible,.as-custom input:focus-visible,.as-pagefilter select:focus-visible{outline:2px solid var(--accent);outline-offset:1px;}
        .as-custom{display:flex;align-items:center;gap:6px;margin-left:auto;padding:3px 4px 3px 10px;
                   border-left:1px solid var(--line);}
        .as-custom.active{background:var(--accent-soft);border-radius:8px;border-left-color:transparent;}
        .as-custom label{font-size:11.5px;color:var(--ink-3);}
        .as-custom input[type=date]{font-size:12px;height:28px;border:1px solid #d7dbe0;border-radius:7px;padding:0 6px;color:var(--ink-2);}
        .as-pagefilter{display:flex;align-items:center;gap:8px;flex:1;}
        .as-pagefilter select{font-size:12.5px;height:28px;min-width:260px;max-width:100%;border:1px solid #d7dbe0;
                              border-radius:7px;padding:0 8px;color:var(--ink-2);}
        .as-hint{font-size:11.5px;color:var(--ink-3);font-style:normal;}

        /* Summary: one headline, three supporting */
        .as-sum{display:grid;grid-template-columns:minmax(260px,1fr) 2fr;gap:12px;margin-bottom:16px;}
        .as-sum-hero{background:linear-gradient(135deg,#1f2937,#111827);color:#fff;border-radius:var(--r);padding:18px 20px;}
        .as-sum-hero .k{font-size:10.5px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#f0b071;}
        .as-sum-hero .v{font-size:46px;font-weight:800;line-height:1.05;margin-top:4px;font-variant-numeric:tabular-nums;}
        .as-sum-hero .v .u{font-size:22px;font-weight:600;margin-left:2px;color:#f0b071;}
        .as-sum-hero .s{font-size:12px;color:#cbd5e1;margin-top:6px;}
        .as-sum-side{display:grid;grid-template-columns:repeat(3,1fr);gap:12px;}
        .as-sum-cell{background:var(--surface);border:1px solid var(--line);border-radius:var(--r);
                     padding:18px 20px;display:flex;flex-direction:column;justify-content:center;}
        .as-sum-cell .v{font-size:30px;font-weight:700;color:var(--ink);line-height:1;font-variant-numeric:tabular-nums;}
        .as-sum-cell .k{font-size:10.5px;font-weight:700;color:var(--ink-3);text-transform:uppercase;letter-spacing:.07em;margin-top:7px;}
        .as-sum-cell.hi .v{color:var(--accent);}

        /* Cards */
        .as-card{background:var(--surface);border:1px solid var(--line);border-radius:var(--r);padding:20px 22px;margin-bottom:16px;}
        .as-card-head{margin-bottom:16px;}
        .as-card-head.with-aside{display:flex;justify-content:space-between;align-items:flex-start;gap:20px;flex-wrap:wrap;}
        .as-card-head h3{margin:0;font-size:15px;font-weight:700;color:var(--ink);}
        .as-card-head p{margin:2px 0 0;font-size:12px;color:var(--ink-3);}
        .as-card-aside{display:flex;gap:22px;text-align:right;}
        .as-card-aside b{display:block;font-size:22px;font-weight:700;color:var(--ink);line-height:1;font-variant-numeric:tabular-nums;}
        .as-card-aside div:first-child b{color:var(--accent);}
        .as-card-aside span{font-size:10px;color:var(--ink-3);text-transform:uppercase;letter-spacing:.07em;font-weight:600;}

        .as-sum-hero .v.na{color:#94a3b8;}
        .as-sum-hero .s2{font-size:12px;color:#cbd5e1;margin-top:10px;padding-top:10px;border-top:1px solid rgba(255,255,255,.12);}
        .as-sum-hero .s2 b{color:#fff;}
        .as-gapnote{background:#fffbeb;border:1px solid #fde68a;color:#78350f;border-radius:var(--r);padding:11px 15px;
                    font-size:12.5px;line-height:1.6;margin:-4px 0 16px;}

        /* Conversion over time */
        .as-trend-key{display:flex;gap:16px;font-size:11.5px;color:var(--ink-2);align-items:center;flex-wrap:wrap;}
        .as-trend-key .sw{display:inline-block;width:16px;height:3px;border-radius:2px;vertical-align:middle;margin-right:5px;}
        .as-trend-key .sw.start{background:var(--accent);}
        .as-trend-key .sw.visit{background:#94a3b8;}
        .as-trend{position:relative;height:180px;margin-left:40px;}
        .as-trend svg{position:absolute;inset:0;width:100%;height:100%;overflow:visible;}
        .as-trend .grid{stroke:var(--line);stroke-dasharray:4 4;stroke-width:1;vector-effect:non-scaling-stroke;}
        .as-trend .grid.base{stroke-dasharray:none;}
        .as-trend polyline{fill:none;stroke-width:2.5;stroke-linejoin:round;stroke-linecap:round;vector-effect:non-scaling-stroke;}
        .as-trend polyline.start{stroke:var(--accent);}
        .as-trend polyline.visit{stroke:#94a3b8;stroke-width:1.5;stroke-dasharray:5 4;}
        .as-trend rect.gap{fill:#fde68a;opacity:.35;}
        .as-trend-y span{position:absolute;left:-40px;width:34px;text-align:right;font-size:10px;color:var(--ink-3);transform:translateY(-50%);font-variant-numeric:tabular-nums;}
        .as-trend-pts{position:absolute;inset:0;}
        .as-trend-pts .pt{position:absolute;width:9px;height:9px;margin:-4.5px 0 0 -4.5px;border-radius:50%;background:#fff;border:2px solid var(--accent);cursor:default;}
        .as-trend-pts .pt:hover{transform:scale(1.4);}
        .as-trend-pts .pt.is-gap{border-color:#d97706;background:#fde68a;border-style:dashed;}
        .as-trend-pts .pt.is-partial{background:#fde68a;}
        .as-trend-x{display:flex;justify-content:space-between;font-size:10.5px;color:var(--ink-3);margin:8px 0 0 40px;}
        .as-legend .sw.gapsw{background:#fde68a;}

        /* Funnel steps */
        .as-step{display:grid;grid-template-columns:26px 1fr;gap:12px;padding:10px 10px 10px 6px;border-radius:9px;}
        .as-step + .as-step{margin-top:2px;}
        .as-step.is-worst{background:#fef4f4;}
        .as-step-n{width:22px;height:22px;border-radius:50%;background:var(--surface-2);color:var(--ink-3);
                   font-size:11px;font-weight:700;display:flex;align-items:center;justify-content:center;margin-top:1px;}
        .as-step.is-worst .as-step-n{background:#fde2e2;color:var(--bad);}
        .as-step-top{display:flex;justify-content:space-between;align-items:baseline;gap:12px;}
        .as-step-lbl{font-size:13px;color:var(--ink);font-weight:500;}
        .as-step-cnt{font-size:14px;font-weight:700;color:var(--ink);font-variant-numeric:tabular-nums;white-space:nowrap;}
        .as-step-cnt .of{font-size:11.5px;font-weight:600;color:var(--ink-3);margin-left:8px;}
        .as-step-track{height:8px;border-radius:5px;background:var(--line-2);margin:7px 0 5px;overflow:hidden;}
        .as-step-fill{height:100%;border-radius:5px;background:var(--accent);}
        .as-step.is-worst .as-step-fill{background:#ef5f5f;}
        .as-step.is-zero .as-step-fill{background:var(--line);}
        .as-step.is-zero .as-step-lbl,.as-step.is-zero .as-step-cnt{color:var(--ink-3);}
        .as-step-foot{display:flex;gap:12px;font-size:11.5px;color:var(--ink-3);align-items:center;flex-wrap:wrap;}
        .as-step-foot .lost{color:var(--bad);font-weight:600;}
        .as-step-foot .flag{background:#fde2e2;color:var(--bad);font-size:9.5px;font-weight:700;text-transform:uppercase;
                            letter-spacing:.05em;padding:2px 7px;border-radius:999px;}

        /* Daily chart */
        .as-chart{position:relative;height:130px;padding-left:34px;}
        .as-chart-grid{position:absolute;inset:0 0 0 34px;}
        .as-chart-grid span{position:absolute;left:0;right:0;border-top:1px dashed var(--line);}
        .as-chart-grid i{position:absolute;left:-34px;top:-7px;font-size:10px;color:var(--ink-3);font-style:normal;
                         font-variant-numeric:tabular-nums;width:28px;text-align:right;}
        .as-chart-bars{position:absolute;inset:0 0 0 34px;display:flex;align-items:flex-end;gap:2px;}
        .as-bar{flex:1;height:100%;display:flex;flex-direction:column;justify-content:flex-end;min-width:0;position:relative;}
        .as-bar .b{width:100%;background:var(--accent);border-radius:3px 3px 0 0;}
        .as-bar.zero .b{background:var(--line);}
        .as-bar.peak .b{background:#c96400;}
        .as-bar.win-before .b{background:#94a3b8;}
        .as-bar.win-after .b{background:var(--accent);}
        .as-bar.win-day .b{background:var(--mark);opacity:.4;}
        .as-mark{position:absolute;top:-2px;bottom:0;left:50%;width:2px;margin-left:-1px;background:var(--mark);}
        .as-mark:before{content:"";position:absolute;top:-4px;left:-2px;width:6px;height:6px;border-radius:50%;background:var(--mark);}
        .as-chart-axis{display:flex;justify-content:space-between;font-size:10.5px;color:var(--ink-3);margin:6px 0 0 34px;}
        .as-legend{display:flex;align-items:center;gap:6px;flex-wrap:wrap;font-size:11px;color:var(--ink-3);margin:10px 0 0 34px;}
        .as-legend .sw{display:inline-block;width:10px;height:10px;border-radius:3px;background:var(--line);}
        .as-legend .sw.before{background:#94a3b8;} .as-legend .sw.after{background:var(--accent);}
        .as-legend .sw.day{background:var(--mark);opacity:.5;} .as-legend .sw.mark{background:var(--mark);width:3px;height:12px;border-radius:2px;}

        /* Send health */
        .as-health{display:flex;align-items:center;gap:22px;}
        .as-health.tone-good{color:var(--good);} .as-health.tone-warn{color:var(--warn);} .as-health.tone-bad{color:var(--bad);}
        .as-health-dial{position:relative;width:64px;height:64px;flex-shrink:0;}
        .as-health-dial svg{width:64px;height:64px;transform:rotate(-90deg);}
        .as-health-dial b{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:14px;font-weight:700;}
        .as-health-text h3{margin:0;font-size:15px;font-weight:700;color:var(--ink);}
        .as-health-text p{margin:3px 0 0;font-size:12.5px;color:var(--ink-2);}
        .as-health-text .bad{color:var(--bad);}
        .as-health-text .as-hint{display:block;margin-top:2px;}

        /* Change history */
        .as-ch-head{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;}
        .as-ch-help{margin-top:8px;font-size:12px;color:var(--ink-2);max-width:760px;}
        .as-ch-help > summary{cursor:pointer;color:var(--accent);font-weight:600;font-size:12px;}
        .as-ch-help > summary:focus-visible{outline:2px solid var(--accent);outline-offset:2px;}
        .as-ch-help > div{background:var(--surface-2);border-radius:9px;padding:12px 14px;margin-top:8px;line-height:1.6;}
        .as-ch-help p{margin:0 0 8px;} .as-ch-help p:last-child{margin:0;}
        .as-ch-help ul{margin:4px 0 10px;padding:0;list-style:none;display:grid;gap:5px;}
        .as-ch-help li .as-ch-badge{min-width:150px;text-align:center;margin-right:8px;}
        .as-ch-list{margin-top:14px;border-left:2px solid var(--line-2);padding-left:0;}
        .as-ch-row{border-bottom:1px solid var(--line-2);}
        .as-ch-row:last-child{border-bottom:0;}
        .as-ch-row.is-comparing{background:var(--accent-soft);border-left:3px solid var(--accent);margin-left:-2px;}
        .as-ch-row > summary{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:11px 10px;cursor:pointer;
                             font-size:12.5px;list-style:none;}
        .as-ch-row > summary::-webkit-details-marker{display:none;}
        .as-ch-row > summary:before{content:"";width:7px;height:7px;border-radius:50%;background:var(--ink-3);
                                    flex-shrink:0;margin-left:-13px;outline:3px solid #fff;}
        .as-ch-row[open] > summary:before,.as-ch-row.is-comparing > summary:before{background:var(--accent);}
        .as-ch-row > summary:hover{background:var(--surface-2);}
        .as-ch-row > summary:focus-visible{outline:2px solid var(--accent);outline-offset:-2px;}
        .as-ch-row .date{color:var(--ink-3);width:84px;flex-shrink:0;font-variant-numeric:tabular-nums;}
        .as-ch-row .title{font-weight:600;color:var(--ink);flex:1;min-width:170px;}
        .as-ch-row .where{color:var(--ink-3);font-size:11px;max-width:200px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
        .as-ch-badge{display:inline-block;padding:2px 8px;border-radius:999px;font-size:10px;font-weight:700;
                     letter-spacing:.03em;background:var(--line-2);color:var(--ink-2);white-space:nowrap;}
        .as-ch-badge.type{background:#eef2ff;color:#4338ca;}
        .as-ch-badge.tone-good{background:#dcfce7;color:var(--good);}
        .as-ch-badge.tone-bad{background:#fee2e2;color:var(--bad);}
        .as-ch-badge.tone-flat{background:var(--line-2);color:var(--ink-2);}
        .as-ch-badge.tone-muted{background:var(--surface-2);color:var(--ink-3);}
        .as-ch-body{padding:2px 10px 16px 26px;font-size:12.5px;color:var(--ink-2);}
        .as-ch-ba{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:10px;}
        .as-ch-ba .k{display:block;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:var(--ink-3);margin-bottom:2px;}
        .as-ch-ba p{margin:0;white-space:pre-wrap;color:var(--ink);}
        .as-ch-det{margin:0 0 8px;white-space:pre-wrap;}
        .as-ch-meta{margin:0 0 10px;font-size:11px;color:var(--ink-3);}
        .as-ch-rowactions{display:flex;align-items:center;gap:8px;flex-wrap:wrap;}
        .as-ch-rowactions form{display:inline;}
        .as-ch-rowactions .delete{color:var(--bad);}
        .as-ch-warn{background:#fffbeb;border:1px solid #fde68a;color:#92400e;border-radius:8px;padding:9px 12px;font-size:12px;margin:12px 0;}

        /* Add / edit form */
        .as-ch-form{background:var(--surface-2);border:1px solid var(--line);border-radius:10px;padding:16px 18px;margin:12px 0;}
        .as-ch-form .grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px;}
        .as-ch-form .grid.two{grid-template-columns:1fr 1fr;}
        .as-ch-form p{margin:0 0 12px;}
        .as-ch-form label{display:block;font-size:10.5px;font-weight:700;color:var(--ink-2);text-transform:uppercase;letter-spacing:.05em;margin-bottom:4px;}
        .as-ch-form label .hint{text-transform:none;letter-spacing:0;font-weight:400;color:var(--ink-3);}
        .as-ch-form input[type=text],.as-ch-form input[type=datetime-local],.as-ch-form select,.as-ch-form textarea{
          width:100%;font-size:13px;border:1px solid #d7dbe0;border-radius:8px;padding:6px 9px;background:#fff;}
        .as-ch-form :is(input,select,textarea):focus-visible{outline:2px solid var(--accent);outline-offset:0;border-color:var(--accent);}
        .as-ch-form .submit{margin:4px 0 0;display:flex;gap:8px;}

        /* Compare */
        .as-ch-compare{border-color:#f6c389;box-shadow:0 0 0 3px #fff6ec;}
        .as-ch-cmp-head{display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;margin-bottom:14px;}
        .as-ch-cmp-title{font-size:15px;font-weight:700;color:var(--ink);}
        .as-ch-cmp-sub{font-size:11.5px;color:var(--ink-3);max-width:620px;line-height:1.6;margin-top:2px;}
        .as-ch-cmp-actions{display:flex;align-items:center;gap:8px;}
        .as-ch-winpick{display:inline-flex;gap:2px;background:var(--surface-2);padding:2px;border-radius:9px;}
        .as-ch-winpick a{font-size:11.5px;padding:4px 10px;border-radius:7px;color:var(--ink-2);text-decoration:none;}
        .as-ch-winpick a.active{background:var(--accent);color:#fff;font-weight:600;}
        .as-ch-winpick a:focus-visible{outline:2px solid var(--accent);}
        .as-ch-verdict{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap;border-radius:9px;padding:11px 15px;font-size:13px;margin-bottom:14px;}
        .as-ch-verdict strong{font-size:14px;}
        .as-ch-verdict span{font-size:12px;opacity:.9;}
        .as-ch-verdict.tone-good{background:#dcfce7;color:#14532d;}
        .as-ch-verdict.tone-bad{background:#fee2e2;color:#7f1d1d;}
        .as-ch-verdict.tone-flat{background:var(--line-2);color:#334155;}
        .as-ch-verdict.tone-muted{background:var(--surface-2);color:var(--ink-2);}
        .as-ch-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:18px;}
        .as-ch-stat{background:var(--surface-2);border-radius:10px;padding:13px 15px;}
        .as-ch-stat .lbl{font-size:10px;font-weight:700;color:var(--ink-3);text-transform:uppercase;letter-spacing:.06em;}
        .as-ch-stat .nums{display:flex;align-items:baseline;gap:6px;margin-top:7px;font-variant-numeric:tabular-nums;}
        .as-ch-stat .b{font-size:15px;color:var(--ink-3);font-weight:600;}
        .as-ch-stat .arrow{color:#cbd5e1;font-size:11px;}
        .as-ch-stat .a{font-size:22px;font-weight:700;color:var(--ink);}
        .as-ch-stat .delta{font-size:11px;font-weight:600;margin-top:3px;}
        .as-ch-stat .delta.tone-good{color:var(--good);} .as-ch-stat .delta.tone-bad{color:var(--bad);} .as-ch-stat .delta.tone-flat{color:var(--ink-3);}
        .as-ch-funnel{width:100%;border-collapse:collapse;font-size:12.5px;font-variant-numeric:tabular-nums;}
        .as-ch-funnel th,.as-ch-funnel td{text-align:right;padding:8px 10px;border-bottom:1px solid var(--line-2);}
        .as-ch-funnel thead th{font-size:10px;text-transform:uppercase;letter-spacing:.06em;color:var(--ink-3);}
        .as-ch-funnel thead th:first-child{text-align:left;}
        .as-ch-funnel thead th .sub{display:block;font-size:9.5px;font-weight:500;text-transform:none;letter-spacing:0;color:#b6bcc6;margin-top:1px;}
        .as-ch-funnel td b{color:var(--ink);font-weight:700;}
        .as-ch-stat.hero{background:#fff4e8;box-shadow:inset 0 0 0 1.5px #f6c389;}
        .as-ch-stat.hero .a{color:var(--accent);}
        .as-ch-funnel th[scope=row]{text-align:left;font-weight:500;color:var(--ink);}
        .as-ch-funnel td.tone-good{color:var(--good);font-weight:600;}
        .as-ch-funnel td.tone-bad{color:var(--bad);font-weight:600;}
        .as-ch-funnel td.tone-flat{color:var(--ink-3);}
        .as-ch-caveat{font-size:11px;color:var(--ink-3);margin:14px 0 0;line-height:1.6;}
        .as-ch-plain{font-size:12.5px;color:var(--ink-2);margin:-6px 0 14px;line-height:1.6;max-width:760px;}

        /* Phone */
        @media (max-width:782px){
          .as-sum{grid-template-columns:1fr;}
          .as-sum-side{grid-template-columns:repeat(3,1fr);}
          .as-sum-cell{padding:13px;}
          .as-sum-cell .v{font-size:22px;}
          .as-toolbar-key{width:auto;}
          .as-custom{margin-left:0;width:100%;border-left:0;padding-left:0;flex-wrap:wrap;}
          .as-custom input[type=date]{flex:1;min-width:120px;}
          .as-pagefilter select{min-width:0;width:100%;}
          .as-card{padding:16px;}
          .as-step{grid-template-columns:22px 1fr;gap:9px;padding:9px 2px;}
          .as-step-top{flex-wrap:wrap;gap:2px;}
          .as-ch-stats{grid-template-columns:1fr 1fr;}
          .as-ch-ba,.as-ch-form .grid,.as-ch-form .grid.two{grid-template-columns:1fr;}
          .as-ch-row .date{width:auto;}
          .as-ch-row .where{max-width:100%;}
          .as-ch-body{padding-left:14px;}
          .as-ch-cmp-actions{width:100%;justify-content:space-between;}
          .as-ch-funnel th,.as-ch-funnel td{padding:7px 4px;}
          .as-health{gap:14px;}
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
        try {
            foreach ( as_ch_list( [ 'from' => $chart_from, 'to' => $chart_to ] ) as $c ) {
                $d = substr( (string) $c['date'], 0, 10 );
                $marks[ $d ][] = $c['title'];
            }
        } catch ( \Throwable $e ) { $marks = []; }
        ?>

        <?php if ( ! $ev_exists ): ?>
        <div class="as-card" style="background:#fffbeb;border-color:#fde68a;color:#92400e;">
            ⏳ Analytics event tracking table is being set up. Data will appear here after the first form view is recorded.
        </div>
        <?php else: ?>

        <?php if ( $cmp ) {
            try { as_ch_render_compare( $cmp, $base_url ); }
            catch ( \Throwable $e ) { echo '<div class="as-card as-ch-warn">This section could not load.</div>'; }
        } else { ?>

        <!-- Summary -->
        <?php
        /* Totals count everything. Rates and the funnel leave out the days the
           tracker missed, so a ratio never divides complete leads by
           incomplete visits. */
        $gap_days = as_an_gap_days( $an_from, $an_to, $page_f );
        $clean    = $gap_days ? as_an_metrics( $an_from, $an_to, $page_f, $gap_days ) : $metrics;
        $rates    = as_an_rates( $clean );
        /* Every day in range was a missed day: there is nothing to rate. 0%
           would read as "nobody converted", which is not what happened. */
        $no_clean = $gap_days && $clean['views'] === 0 && $clean['starts'] === 0;
        if ( $no_clean ) $rates = [ 'start' => null, 'visit' => null, 'gap' => true ];
        ?>
        <section class="as-sum" aria-label="Summary">
            <div class="as-sum-hero">
                <div class="k">Conversion · started → lead</div>
                <?php if ( $rates['start'] !== null ): ?>
                    <div class="v"><?= number_format( (float) $rates['start'], 1 ) ?><span class="u">%</span></div>
                    <div class="s"><?= number_format( $clean['submitted'] ) ?> of <?= number_format( $clean['starts'] ) ?> people who started the form sent it<?= $gap_days ? '*' : '' ?></div>
                <?php else: ?>
                    <div class="v na">—</div>
                    <div class="s"><?php if ( $no_clean ): ?>
                        No day in this range has visit data — the tracker was down for all of it. <?= number_format( $submitted ) ?> leads still came in.
                    <?php else: ?>
                        Can't be worked out for this range: <?= number_format( $submitted ) ?> leads but only <?= number_format( $starts ) ?> starts recorded, so some visits weren't tracked.
                    <?php endif; ?></div>
                <?php endif; ?>
                <div class="s2">
                    Visit → lead:
                    <?= $rates['visit'] !== null ? '<b>' . number_format( (float) $rates['visit'], 1 ) . '%</b> of ' . number_format( $clean['views'] ) . ' visitors' : '<b>—</b> visits incomplete' ?>
                </div>
            </div>
            <div class="as-sum-side">
                <div class="as-sum-cell"><div class="v"><?= number_format( $views ) ?></div><div class="k">Visitors</div></div>
                <div class="as-sum-cell"><div class="v"><?= number_format( $starts ) ?></div><div class="k">Started</div></div>
                <div class="as-sum-cell hi"><div class="v"><?= number_format( $submitted ) ?></div><div class="k">Leads</div></div>
            </div>
        </section>

        <?php if ( $gap_days ): ?>
        <div class="as-gapnote" role="note">
            <strong>* <?= count( $gap_days ) ?> day<?= count( $gap_days ) === 1 ? '' : 's' ?> in this range have leads but no recorded visits (<?= esc_html( as_an_gap_label( $gap_days ) ) ?>).</strong>
            The visit tracker was down then, so those days are left out of the conversion rates, the trend and the funnel —
            otherwise complete leads would be divided by incomplete visits and the percentages would come out too high.
            The Visitors, Started and Leads totals above still include them.
        </div>
        <?php endif; ?>

        <!-- Conversion over time -->
        <?php
        $trend = as_an_buckets( $an_from, $an_to, $page_f );
        $tb    = $trend['buckets'];
        $vals  = array_filter( array_merge( array_column( $tb, 'rate_start' ), array_column( $tb, 'rate_visit' ) ), fn( $v ) => $v !== null );
        $tmax  = $vals ? max( 10, (int) ( ceil( max( $vals ) / 10 ) * 10 ) ) : 100;
        $n     = count( $tb );
        $W = 1000; $H = 180; $padL = 0; $padR = 0;
        $x = fn( $i ) => $n <= 1 ? $W / 2 : round( $i / ( $n - 1 ) * $W, 1 );
        $y = fn( $v ) => round( $H - ( $v / $tmax ) * $H, 1 );
        $line = function ( string $key ) use ( $tb, $x, $y ) {
            $pts = []; $runs = [];
            foreach ( $tb as $i => $b ) {
                if ( $b[ $key ] === null ) { if ( $pts ) { $runs[] = $pts; $pts = []; } continue; }
                $pts[] = $x( $i ) . ',' . $y( $b[ $key ] );
            }
            if ( $pts ) $runs[] = $pts;
            return $runs;   /* broken into runs so a gap is a gap, not a slope */
        };
        $unit_word = [ 'day' => 'day', 'week' => 'week', 'month' => 'month' ][ $trend['unit'] ];
        ?>
        <section class="as-card">
            <header class="as-card-head with-aside">
                <div>
                    <h3>Conversion over time</h3>
                    <p>Each point is one <?= esc_html( $unit_word ) ?>. <?= esc_html( $range['label'] ) ?>. Hover a point for the counts behind it.</p>
                </div>
                <div class="as-trend-key">
                    <span><i class="sw start"></i> Started → lead</span>
                    <span><i class="sw visit"></i> Visit → lead</span>
                </div>
            </header>
            <?php if ( ! $vals ): ?>
                <p class="as-hint" style="margin:6px 0 4px">No conversion data in this range yet.</p>
            <?php else: ?>
            <div class="as-trend">
                <div class="as-trend-y" aria-hidden="true">
                    <span style="top:0"><?= (int) $tmax ?>%</span>
                    <span style="top:50%"><?= (int) ( $tmax / 2 ) ?>%</span>
                    <span style="top:100%">0%</span>
                </div>
                <svg viewBox="0 0 <?= $W ?> <?= $H ?>" preserveAspectRatio="none" role="img"
                     aria-label="Conversion rate per <?= esc_attr( $unit_word ) ?>, started to lead and visit to lead">
                    <line x1="0" y1="0" x2="<?= $W ?>" y2="0" class="grid"/>
                    <line x1="0" y1="<?= $H / 2 ?>" x2="<?= $W ?>" y2="<?= $H / 2 ?>" class="grid"/>
                    <line x1="0" y1="<?= $H ?>" x2="<?= $W ?>" y2="<?= $H ?>" class="grid base"/>
                    <?php foreach ( $tb as $i => $b ): if ( ! $b['gap'] ) continue;
                        $w0 = $n <= 1 ? $W : $W / max( 1, $n - 1 ); ?>
                        <rect class="gap" x="<?= max( 0, $x( $i ) - $w0 / 2 ) ?>" y="0" width="<?= $w0 ?>" height="<?= $H ?>"><title><?= esc_html( $b['label'] . ': ' . number_format( $b['submitted'] ) . ' leads, but visits were not recorded — no rate' ) ?></title></rect>
                    <?php endforeach; ?>
                    <?php foreach ( $line( 'rate_visit' ) as $run ): ?>
                        <polyline class="visit" points="<?= esc_attr( implode( ' ', $run ) ) ?>"/>
                    <?php endforeach; ?>
                    <?php foreach ( $line( 'rate_start' ) as $run ): ?>
                        <polyline class="start" points="<?= esc_attr( implode( ' ', $run ) ) ?>"/>
                    <?php endforeach; ?>
                </svg>
                <div class="as-trend-pts">
                <?php foreach ( $tb as $i => $b ):
                    $tip = $b['label'] . ': '
                         . ( $b['gap'] ? number_format( $b['submitted'] ) . ' leads, visits not recorded'
                                       : number_format( $b['clean']['starts'] ) . ' started, ' . number_format( $b['clean']['submitted'] ) . ' leads'
                                         . ( $b['rate_start'] !== null ? ' — ' . number_format( $b['rate_start'], 1 ) . '%' : '' )
                                         . ( $b['partial'] ? ' (' . $b['missed'] . ' of ' . $b['days'] . ' days had no visit data and are left out)' : '' ) );
                    $left = $n <= 1 ? 50 : $i / ( $n - 1 ) * 100;
                    if ( $b['rate_start'] === null ) continue;   /* a week with no clean data has no point, only shading */ ?>
                    <span class="pt <?= $b['gap'] ? 'is-gap' : '' ?> <?= $b['partial'] ? 'is-partial' : '' ?>" title=""<?= esc_attr( $tip ) ?>"
                          style="left:<?= round( $left, 2 ) ?>%;top:<?= $b['gap'] ? 50 : round( 100 - $b['rate_start'] / $tmax * 100, 2 ) ?>%"></span>
                <?php endforeach; ?>
                </div>
            </div>
            <div class="as-trend-x">
                <span><?= esc_html( $tb[0]['label'] ) ?></span>
                <?php if ( $n > 2 ): ?><span><?= esc_html( $tb[ (int) floor( ( $n - 1 ) / 2 ) ]['label'] ) ?></span><?php endif; ?>
                <span><?= esc_html( $tb[ $n - 1 ]['label'] ) ?></span>
            </div>
            <?php if ( array_filter( array_column( $tb, 'gap' ) ) || array_filter( array_column( $tb, 'partial' ) ) ): ?>
                <p class="as-legend"><span class="sw gapsw"></span> shaded: no visit data, nothing plotted · filled yellow point: some days missing, rate from the rest</p>
            <?php endif; ?>
            <?php endif; ?>
        </section>

        <!-- Funnel -->
        <section class="as-card">
            <header class="as-card-head">
                <h3>Where people drop</h3>
                <p>Each step as a share of the one above it. <?= esc_html( $range['label'] ) ?><?= $page_f !== '' ? ' · ' . esc_html( $page_f ) : '' ?><?= $gap_days ? ', leaving out the ' . count( $gap_days ) . ' days without visit data' : '' ?>.</p>
            </header>
            <?php
            [ $funnel_rows, $worst ] = as_an_funnel_rows( $clean );
            $fmax = max( 1, max( array_column( $funnel_rows, 'cnt' ) ) );
            foreach ( $funnel_rows as $i => $row ):
                $cnt = (int) $row['cnt'];
            ?>
            <div class="as-step <?= $i === $worst ? 'is-worst' : '' ?> <?= $cnt === 0 ? 'is-zero' : '' ?>">
                <div class="as-step-n"><?= $i + 1 ?></div>
                <div class="as-step-main">
                    <div class="as-step-top">
                        <span class="as-step-lbl"><?= esc_html( $row['lbl'] ) ?></span>
                        <span class="as-step-cnt"><?= number_format( $cnt ) ?><span class="of"><?= (int) $row['of_top'] ?>%</span></span>
                    </div>
                    <div class="as-step-track"><div class="as-step-fill" style="width:<?= max( round( $cnt / $fmax * 100 ), 1 ) ?>%"></div></div>
                    <?php if ( $i > 0 ): ?>
                    <div class="as-step-foot">
                        <span><?= (int) $row['of_prev'] ?>% continued</span>
                        <?php if ( $row['lost'] > 0 ): ?>
                            <span class="lost"><?= number_format( (int) $row['lost'] ) ?> left here</span>
                        <?php endif; ?>
                        <?php if ( $i === $worst ): ?><span class="flag">biggest drop</span><?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </section>

        <?php } /* end normal (non-compare) tiles + funnel */ ?>

        <!-- Daily submissions -->
        <section class="as-card">
            <header class="as-card-head with-aside">
                <div>
                    <h3>Over time</h3>
                    <p><?= $page_f !== '' ? 'Completions on this page per day' : 'Submissions per day' ?> ·
                       <?= $cmp ? esc_html( $chart_from . ' → ' . $chart_to . ', both comparison windows' ) : esc_html( $range['label'] ) ?></p>
                </div>
                <div class="as-card-aside">
                    <div><b><?= number_format( $cmp ? array_sum( array_column( $daily_filled, 'cnt' ) ) : $submitted ) ?></b><span>total</span></div>
                    <div><b><?= (int) $daily_max ?></b><span>peak day</span></div>
                </div>
            </header>

            <div class="as-chart">
                <div class="as-chart-grid" aria-hidden="true">
                    <span style="bottom:100%"><i><?= (int) $daily_max ?></i></span>
                    <span style="bottom:50%"><i><?= (int) round( $daily_max / 2 ) ?></i></span>
                    <span style="bottom:0"><i>0</i></span>
                </div>
                <div class="as-chart-bars">
                <?php foreach ( $daily_filled as $d ):
                    $side = '';
                    if ( $cmp ) {
                        if ( $d['date'] >= $cmp['windows']['before'][0] && $d['date'] <= $cmp['windows']['before'][1] ) $side = 'win-before';
                        elseif ( $d['date'] >= $cmp['windows']['after'][0] && $d['date'] <= $cmp['windows']['after'][1] ) $side = 'win-after';
                        elseif ( $d['date'] === $cmp['windows']['change_day'] ) $side = 'win-day';
                    }
                    $mark  = $marks[ $d['date'] ] ?? [];
                    $peak  = $d['cnt'] === (int) $daily_max && $d['cnt'] > 0;
                    $title = $d['day'] . ': ' . $d['cnt'] . ( $mark ? ' — ' . implode( '; ', $mark ) : '' );
                ?>
                    <div class="as-bar <?= $d['cnt'] === 0 ? 'zero' : '' ?> <?= esc_attr( $side ) ?> <?= $peak ? 'peak' : '' ?>" title="<?= esc_attr( $title ) ?>">
                        <?php if ( $mark ): ?><span class="as-mark" title="<?= esc_attr( $d['day'] . ' — ' . implode( '; ', $mark ) ) ?>" aria-hidden="true"></span><?php endif; ?>
                        <div class="b" style="height:<?= $d['cnt'] > 0 ? max( round( $d['cnt'] / $daily_max * 100 ), 3 ) : 2 ?>%"></div>
                    </div>
                <?php endforeach; ?>
                </div>
            </div>
            <div class="as-chart-axis">
                <span><?= esc_html( $daily_filled[0]['day'] ) ?></span>
                <span><?= esc_html( $daily_filled[ count( $daily_filled ) - 1 ]['day'] ) ?></span>
            </div>
            <?php if ( $cmp ): ?>
                <p class="as-legend"><span class="sw before"></span> before <span class="sw day"></span> change day, not counted <span class="sw after"></span> after</p>
            <?php elseif ( $marks ): ?>
                <p class="as-legend"><span class="sw mark"></span> a logged change — hover for its title</p>
            <?php endif; ?>
        </section>

        <?php
        try { as_ch_render_section( $range, $page_f, $base_url, $cmp_id ); }
        catch ( \Throwable $e ) { echo '<div class="as-card as-ch-warn">This section could not load.</div>'; }
        ?>

        <!-- GHL send health -->
        <?php $ok_pct = $entries_cnt > 0 ? round( $entries_ok / $entries_cnt * 100 ) : 100;
              $tone   = $ok_pct >= 90 ? 'good' : ( $ok_pct >= 70 ? 'warn' : 'bad' ); ?>
        <section class="as-card as-health tone-<?= esc_attr( $tone ) ?>">
            <div class="as-health-dial" style="--pct:<?= (int) $ok_pct ?>">
                <svg viewBox="0 0 36 36" aria-hidden="true">
                    <circle cx="18" cy="18" r="15.9" fill="none" stroke="currentColor" stroke-opacity=".15" stroke-width="3.5"/>
                    <circle cx="18" cy="18" r="15.9" fill="none" stroke="currentColor" stroke-width="3.5" stroke-dasharray="<?= (int) $ok_pct ?> 100" stroke-linecap="round"/>
                </svg>
                <b><?= (int) $ok_pct ?>%</b>
            </div>
            <div class="as-health-text">
                <h3>Reaching GoHighLevel</h3>
                <p><strong><?= number_format( $entries_ok ) ?></strong> sent<?php if ( $entries_err > 0 ): ?>, <strong class="bad"><?= number_format( $entries_err ) ?></strong> failed and need a call<?php endif; ?> · <?= esc_html( $range['label'] ) ?>
                   <?= $page_f !== '' ? ' · counted across all pages' : '' ?></p>
                <p class="as-hint"><?= number_format( $entries_all ) ?> submissions all time</p>
            </div>
        </section>

        <?php endif; ?>
    </div>
    <?php
}
