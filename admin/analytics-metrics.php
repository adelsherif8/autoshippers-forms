<?php
/**
 * The numbers behind the Analytics screen, in one place.
 *
 * The normal view and the before/after comparison both read through here, so
 * a window can never be counted one way in one place and another way in
 * another. Read-only: nothing in this file writes an event or an entry.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

/* Funnel steps, in the order the form asks them. */
function as_an_steps(): array {
    return [
        'shipping' => 'Shipping details (route & date)',
        'vehicle'  => 'Vehicle details (type & status)',
        'contact'  => 'Contact form reached',
    ];
}

/**
 * Every figure for one date window (inclusive), optionally for one landing page.
 *
 * submitted: the entries table is the source of truth site-wide. Entries carry
 * no page, so a page-filtered view counts the sessions that completed on it.
 */
function as_an_metrics( string $from, string $to, string $page_f = '', array $exclude_days = [] ): array {
    global $wpdb;
    $ev_table = $wpdb->prefix . 'as_events';
    $en_table = $wpdb->prefix . 'as_entries';
    $has_ev   = $wpdb->get_var( "SHOW TABLES LIKE '{$ev_table}'" ) === $ev_table;

    $where    = $wpdb->prepare( 'DATE(created_at) BETWEEN %s AND %s', $from, $to );
    /* Days the tracker missed are left out of both sides, so every ratio
       built from these numbers compares like with like. */
    $exclude_days = array_values( array_filter( $exclude_days, fn( $d ) => preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $d ) ) );
    if ( $exclude_days ) {
        $where .= ' AND DATE(created_at) NOT IN (' . implode( ',', array_map( fn( $d ) => $wpdb->prepare( '%s', $d ), $exclude_days ) ) . ')';
    }
    $ev_where = $where . ( $page_f !== '' ? $wpdb->prepare( ' AND page_url=%s', $page_f ) : '' );

    $out = [
        'from'      => $from,
        'to'        => $to,
        'days'      => max( 1, (int) round( ( strtotime( $to ) - strtotime( $from ) ) / 86400 ) + 1 ),
        'views'     => 0,
        'starts'    => 0,
        'steps'     => [],
        'submitted' => 0,
        'conv'      => 0.0,
        'has_ev'    => $has_ev,
    ];

    $entries_cnt = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$en_table} WHERE {$where}" );

    if ( $has_ev ) {
        $out['views']  = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT session_id) FROM {$ev_table} WHERE event_type='view'  AND {$ev_where}" );
        $out['starts'] = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT session_id) FROM {$ev_table} WHERE event_type='start' AND {$ev_where}" );
        $completes     = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT session_id) FROM {$ev_table} WHERE event_type='complete' AND {$ev_where}" );
        $rows          = $wpdb->get_results( "SELECT step_key, COUNT(DISTINCT session_id) AS cnt FROM {$ev_table} WHERE event_type='step' AND {$ev_where} AND step_key<>'' GROUP BY step_key", ARRAY_A );
        foreach ( $rows ?: [] as $r ) $out['steps'][ $r['step_key'] ] = (int) $r['cnt'];
        $out['submitted'] = $page_f !== '' ? $completes : $entries_cnt;
    } else {
        $out['submitted'] = $entries_cnt;
    }

    $out['conv']       = $out['views']  > 0 ? round( $out['submitted'] / $out['views']  * 100, 1 ) : 0.0;
    /* started → lead: the rate the client reads as conversion */
    $out['conv_start'] = $out['starts'] > 0 ? round( min( $out['submitted'], $out['starts'] ) / $out['starts'] * 100, 1 ) : 0.0;
    return $out;
}

/** Submissions per day across a window, filled so empty days are still columns. */
function as_an_daily( string $from, string $to, string $page_f = '' ): array {
    global $wpdb;
    $ev_table = $wpdb->prefix . 'as_events';
    $en_table = $wpdb->prefix . 'as_entries';
    $has_ev   = $wpdb->get_var( "SHOW TABLES LIKE '{$ev_table}'" ) === $ev_table;
    $where    = $wpdb->prepare( 'DATE(created_at) BETWEEN %s AND %s', $from, $to );

    if ( $page_f !== '' && $has_ev ) {
        $ev_where = $where . $wpdb->prepare( ' AND page_url=%s', $page_f );
        $rows = $wpdb->get_results( "SELECT DATE(created_at) AS day, COUNT(DISTINCT session_id) AS cnt FROM {$ev_table} WHERE event_type='complete' AND {$ev_where} GROUP BY DATE(created_at)", ARRAY_A );
    } else {
        $rows = $wpdb->get_results( "SELECT DATE(created_at) AS day, COUNT(*) AS cnt FROM {$en_table} WHERE {$where} GROUP BY DATE(created_at)", ARRAY_A );
    }
    $map = [];
    foreach ( $rows ?: [] as $r ) $map[ $r['day'] ] = (int) $r['cnt'];

    $days = max( 1, (int) round( ( strtotime( $to ) - strtotime( $from ) ) / 86400 ) + 1 );
    $out  = [];
    for ( $i = 0; $i < $days; $i++ ) {
        $d = date( 'Y-m-d', strtotime( "+{$i} days", strtotime( $from ) ) );
        $out[] = [ 'date' => $d, 'day' => date( 'M j', strtotime( $d ) ), 'cnt' => $map[ $d ] ?? 0 ];
    }
    return $out;
}

/** The funnel as rows, with step-to-step conversion and the worst drop flagged. */
function as_an_funnel_rows( array $m ): array {
    $rows = [
        [ 'key' => 'views',  'lbl' => 'Reached the vehicle shipping quote page', 'cnt' => $m['views'] ],
        [ 'key' => 'starts', 'lbl' => 'Started the form (first interaction)',    'cnt' => $m['starts'] ],
    ];
    foreach ( as_an_steps() as $key => $lbl ) {
        $rows[] = [ 'key' => $key, 'lbl' => $lbl, 'cnt' => $m['steps'][ $key ] ?? 0 ];
    }
    $rows[] = [ 'key' => 'submitted', 'lbl' => 'Submitted form (became a lead)', 'cnt' => $m['submitted'] ];

    $top = (int) ( $rows[0]['cnt'] ?? 0 );
    $worst = -1; $worst_lost = 0;
    foreach ( $rows as $i => $row ) {
        $cnt  = (int) $row['cnt'];
        $prev = $i === 0 ? $cnt : (int) $rows[ $i - 1 ]['cnt'];
        $rows[ $i ]['of_prev'] = $prev > 0 ? round( $cnt / $prev * 100 ) : 0;
        $rows[ $i ]['of_top']  = $top  > 0 ? round( $cnt / $top  * 100 ) : 0;
        $rows[ $i ]['lost']    = $i === 0 ? 0 : max( 0, $prev - $cnt );
        if ( $i > 0 && $rows[ $i ]['lost'] > $worst_lost ) { $worst_lost = $rows[ $i ]['lost']; $worst = $i; }
    }
    return [ $rows, $worst ];
}

/**
 * Per-day visits, starts and submissions across a span, in three queries.
 *
 * The impact badge on every history row needs two windows each. Asking the
 * database per row meant roughly eight queries a row — fine on a small table,
 * wasteful on a long one. This reads the whole span once; the windows are then
 * summed in PHP.
 *
 * Views and starts are unique sessions per day, so summing days slightly
 * overcounts anyone who visited on two days in the same window. That is the
 * same convention the daily chart uses, it is consistent on both sides of a
 * comparison, and the badge is a direction, not an audited figure. The compare
 * panel itself still uses as_an_metrics(), which counts uniquely per window.
 */
function as_an_day_series( string $from, string $to, string $page_f = '' ): array {
    static $cache = [];
    $key = $from . '|' . $to . '|' . $page_f;
    if ( isset( $cache[ $key ] ) ) return $cache[ $key ];

    global $wpdb;
    $ev_table = $wpdb->prefix . 'as_events';
    $en_table = $wpdb->prefix . 'as_entries';
    $has_ev   = $wpdb->get_var( "SHOW TABLES LIKE '{$ev_table}'" ) === $ev_table;

    $where    = $wpdb->prepare( 'DATE(created_at) BETWEEN %s AND %s', $from, $to );
    $ev_where = $where . ( $page_f !== '' ? $wpdb->prepare( ' AND page_url=%s', $page_f ) : '' );

    $out = [];
    $put = function ( $day, $field, $n ) use ( &$out ) {
        if ( ! isset( $out[ $day ] ) ) $out[ $day ] = [ 'views' => 0, 'starts' => 0, 'submitted' => 0 ];
        $out[ $day ][ $field ] = (int) $n;
    };

    if ( $has_ev ) {
        foreach ( (array) $wpdb->get_results(
            "SELECT DATE(created_at) d, event_type e, COUNT(DISTINCT session_id) c
             FROM {$ev_table} WHERE {$ev_where} AND event_type IN ('view','start','complete')
             GROUP BY DATE(created_at), event_type", ARRAY_A ) as $r ) {
            $field = [ 'view' => 'views', 'start' => 'starts', 'complete' => 'submitted' ][ $r['e'] ] ?? null;
            if ( $field ) $put( $r['d'], $field, $r['c'] );
        }
    }
    /* Site-wide, the entries table is the truth for submissions. */
    if ( $page_f === '' ) {
        foreach ( (array) $wpdb->get_results(
            "SELECT DATE(created_at) d, COUNT(*) c FROM {$en_table} WHERE {$where} GROUP BY DATE(created_at)", ARRAY_A ) as $r ) {
            $put( $r['d'], 'submitted', $r['c'] );
        }
    }

    $cache[ $key ] = $out;
    return $out;
}

/** Sum a day series between two dates, shaped like as_an_metrics() output. */
function as_an_sum_days( array $series, string $from, string $to ): array {
    $m = [ 'views' => 0, 'starts' => 0, 'submitted' => 0, 'steps' => [], 'conv' => 0.0,
           'from' => $from, 'to' => $to ];
    $m['missed'] = 0;
    foreach ( $series as $day => $row ) {
        if ( $day < $from || $day > $to ) continue;
        /* leads with no starts = the tracker was down; leave the day out */
        if ( $row['submitted'] > 0 && $row['starts'] === 0 ) { $m['missed']++; continue; }
        $m['views']     += $row['views'];
        $m['starts']    += $row['starts'];
        $m['submitted'] += $row['submitted'];
    }
    $m['conv']       = $m['views']  > 0 ? round( $m['submitted'] / $m['views']  * 100, 1 ) : 0.0;
    $m['conv_start'] = $m['starts'] > 0 ? round( min( $m['submitted'], $m['starts'] ) / $m['starts'] * 100, 1 ) : 0.0;
    return $m;
}

/**
 * Days in a window that have leads but no recorded starts.
 *
 * That cannot happen while the tracker works — every lead started the form —
 * so it is the signature of the tracker being down (it was, 22 Nov – 4 Dec
 * 2026). Rates and the funnel leave these days out; raw totals keep them.
 */
function as_an_gap_days( string $from, string $to, string $page_f = '' ): array {
    $series = as_an_day_series( $from, $to, $page_f );
    $out = [];
    foreach ( $series as $day => $row ) {
        if ( $row['submitted'] > 0 && $row['starts'] === 0 ) $out[] = $day;
    }
    sort( $out );
    if ( count( $out ) < 2 ) return $out;

    /* A dead day that happened to get no leads looks like a quiet day. Inside
       an outage, a day with nothing recorded at all is part of it: counting
       it changes no rate (it is all zeros), but leaving it out splits one
       outage into two in the label. Days with real tracked visits are never
       pulled in. */
    $first = strtotime( $out[0] ); $last = strtotime( end( $out ) );
    for ( $t = $first; $t <= $last; $t += 86400 ) {
        $d   = date( 'Y-m-d', $t );
        $row = $series[ $d ] ?? null;
        if ( in_array( $d, $out, true ) ) continue;
        if ( ! $row || ( $row['views'] === 0 && $row['starts'] === 0 && $row['submitted'] === 0 ) ) $out[] = $d;
    }
    sort( $out );
    return $out;
}

/** "22 Nov – 4 Dec" style label for a sorted list of days, runs collapsed. */
function as_an_gap_label( array $days ): string {
    if ( ! $days ) return '';
    $runs = []; $start = $prev = $days[0];
    foreach ( array_slice( $days, 1 ) as $d ) {
        if ( $d === date( 'Y-m-d', strtotime( $prev . ' +1 day' ) ) ) { $prev = $d; continue; }
        $runs[] = [ $start, $prev ]; $start = $prev = $d;
    }
    $runs[] = [ $start, $prev ];
    return implode( ', ', array_map( fn( $r ) => $r[0] === $r[1]
        ? date( 'j M', strtotime( $r[0] ) )
        : date( 'j M', strtotime( $r[0] ) ) . ' – ' . date( 'j M', strtotime( $r[1] ) ), $runs ) );
}

/**
 * Conversion over time, grouped so the chart stays readable: by day up to a
 * month, by week up to about four months, by month beyond that.
 *
 * Two rates per bucket, both labelled on screen:
 *   started → lead  submitted ÷ people who started the form (the one the
 *                   client reads as "conversion")
 *   visit → lead    submitted ÷ visitors
 *
 * A bucket with submissions but no recorded starts or visits is a hole in the
 * tracking (22 Nov – 4 Dec 2026 was one), not a 100%+ conversion rate. Those
 * are flagged 'gap' and left out of the line rather than plotted.
 */
function as_an_buckets( string $from, string $to, string $page_f = '' ): array {
    $series = as_an_day_series( $from, $to, $page_f );
    $days   = max( 1, (int) round( ( strtotime( $to ) - strtotime( $from ) ) / 86400 ) + 1 );
    $unit   = $days <= 31 ? 'day' : ( $days <= 124 ? 'week' : 'month' );

    $buckets = [];
    for ( $i = 0; $i < $days; $i++ ) {
        $d = date( 'Y-m-d', strtotime( "+{$i} days", strtotime( $from ) ) );
        if ( $unit === 'day' )       { $key = $d;                                   $label = date( 'M j', strtotime( $d ) ); }
        elseif ( $unit === 'week' )  { $mon = date( 'Y-m-d', strtotime( 'monday this week', strtotime( $d ) ) );
                                       $key = $mon;                                 $label = 'Wk ' . date( 'M j', strtotime( $mon ) ); }
        else                         { $key = substr( $d, 0, 7 );                   $label = date( 'M Y', strtotime( $d ) ); }

        if ( ! isset( $buckets[ $key ] ) ) {
            $buckets[ $key ] = [ 'label' => $label, 'from' => $d, 'to' => $d, 'views' => 0, 'starts' => 0, 'submitted' => 0 ];
        }
        $buckets[ $key ]['to'] = $d;
        $row = $series[ $d ] ?? null;
        if ( $row ) {
            $buckets[ $key ]['views']     += $row['views'];
            $buckets[ $key ]['starts']    += $row['starts'];
            $buckets[ $key ]['submitted'] += $row['submitted'];
        }
    }

    /* Rates come from the clean days only: a day with leads and no starts
       would otherwise push a week toward 100%. */
    foreach ( $buckets as &$b ) {
        $cv = $cs = $csub = 0; $missed = 0; $days_in = 0;
        for ( $t = strtotime( $b['from'] ); $t <= strtotime( $b['to'] ); $t += 86400 ) {
            $d = date( 'Y-m-d', $t ); $days_in++;
            $row = $series[ $d ] ?? null;
            if ( ! $row ) continue;
            if ( $row['submitted'] > 0 && $row['starts'] === 0 ) { $missed++; continue; }
            $cv += $row['views']; $cs += $row['starts']; $csub += $row['submitted'];
        }
        $b['missed']     = $missed;
        $b['days']       = $days_in;
        $b['gap']        = $missed > 0 && $cs === 0;          /* nothing clean to plot */
        $b['partial']    = $missed > 0 && $cs > 0;            /* plotted, from the clean days */
        $b['rate_start'] = ( ! $b['gap'] && $cs > 0 ) ? round( min( $csub, $cs ) / $cs * 100, 1 ) : null;
        $b['rate_visit'] = ( ! $b['gap'] && $cv > 0 ) ? round( min( $csub, $cv ) / $cv * 100, 1 ) : null;
        $b['clean']      = [ 'views' => $cv, 'starts' => $cs, 'submitted' => $csub ];
    }
    unset( $b );
    return [ 'unit' => $unit, 'buckets' => array_values( $buckets ) ];
}

/** Whole-range rates, guarded the same way. null = cannot be worked out honestly. */
function as_an_rates( array $m ): array {
    $gap_s = $m['submitted'] > 0 && ( $m['starts'] === 0 || $m['submitted'] > $m['starts'] );
    $gap_v = $m['submitted'] > 0 && ( $m['views']  === 0 || $m['submitted'] > $m['views'] );
    return [
        'start' => $gap_s ? null : ( $m['starts'] > 0 ? round( $m['submitted'] / $m['starts'] * 100, 1 ) : 0.0 ),
        'visit' => $gap_v ? null : ( $m['views']  > 0 ? round( $m['submitted'] / $m['views']  * 100, 1 ) : 0.0 ),
        'gap'   => $gap_s || $gap_v,
    ];
}
