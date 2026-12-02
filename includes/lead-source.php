<?php
defined( 'ABSPATH' ) || exit;

/* ═══════════════════════════════════════════════════════════════
 * Traffic source of the visit (same as Pack Once / CFT Storage).
 * In every page's head, so it is caught on whichever page the visit starts.
 * Saved once per visit in sessionStorage 'lead_src' and never overwritten
 * during it: the referring site ("(direct)" if none or our own site, max 500
 * chars) and the campaign / click IDs of the landing address (also the
 * *_custom names the Google Ads suffix on this account uses). Each lead form
 * sends it as `src`; it is stored with the entry for the source reports.
 * Nothing else about the visitor is stored, and a missing value never stops a form.
 * ═══════════════════════════════════════════════════════════════ */
add_action( 'wp_head', 'as_lead_src_script', 1 );
function as_lead_src_script() {
    if ( is_admin() ) return;
    echo "<script>" . <<<'JS'
(function(){var K='lead_src';
try{if(!sessionStorage.getItem(K)){var r=document.referrer||'',x=false;
try{x=!!r&&new URL(r).hostname.replace(/^www\./,'')!==location.hostname.replace(/^www\./,'');}catch(e){}
var o={referrer:x?r.slice(0,500):'(direct)'},q=new URLSearchParams(location.search),
A={utm_source:['utm_source','utmsource_custom'],utm_medium:['utm_medium','utmmedium_custom'],utm_campaign:['utm_campaign','utmcampaign_custom'],utm_term:['utm_term','utmterm_custom'],utm_content:['utm_content','utmcontent_custom'],gclid:['gclid','gclid_custom'],gbraid:['gbraid'],wbraid:['wbraid'],fbclid:['fbclid'],msclkid:['msclkid']};
for(var k in A){for(var i=0;i<A[k].length;i++){var v=String(q.get(A[k][i])||'').trim();if(v){o[k]=v.slice(0,500);break;}}}
sessionStorage.setItem(K,JSON.stringify(o));}}catch(e){}})();
JS
    . "</script>\n";
}

/**
 * The visit's traffic source posted with a lead as `src` (JSON from sessionStorage 'lead_src'):
 * only the known keys, plain text, max 500 chars each. Never throws — a missing or bad value gives [].
 */
function as_lead_src(): array {
    $out = [];
    try {
        $raw = isset( $_POST['src'] ) ? wp_unslash( $_POST['src'] ) : '';
        if ( is_string( $raw ) && strlen( $raw ) > 20000 ) return $out;
        $in = is_array( $raw ) ? $raw : json_decode( (string) $raw, true );
        if ( ! is_array( $in ) ) return $out;
        foreach ( [ 'referrer', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'gbraid', 'wbraid', 'fbclid', 'msclkid' ] as $k ) {
            if ( ! isset( $in[ $k ] ) || ! is_scalar( $in[ $k ] ) ) continue;
            $v = wp_check_invalid_utf8( wp_strip_all_tags( (string) $in[ $k ] ), true );
            $v = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $v ) );
            $v = function_exists( 'mb_substr' ) ? mb_substr( $v, 0, 500 ) : substr( $v, 0, 500 );
            if ( $v !== '' ) $out[ $k ] = $v;
        }
    } catch ( \Throwable $e ) {
        return [];
    }
    return $out;
}
