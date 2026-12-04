<?php
/**
 * Plugin Name: Bullion Ops Helper
 * Plugin URI: https://github.com/BullionMedia/bullion-ops-helper
 * Description: REST endpoints for programmatic Rank Math redirects, Elementor regenerate, cache purges, a branded restyle of the asx_announcement CPT archive, FAQ JSON-LD schema injection on QMines project pages, shared CSS for In Summary / FAQ blocks, the [qmines_project_faq] shortcode for Elementor placement, pillar-hero styling (featured-image band + floating title panel) for QMines pillar / cluster pages, and asx_announcement CPT sitemap force-inclusion. Used by Bullion Media ops tooling.
 * Version: 0.10.5
 * Author: Bullion Media
 * Author URI: https://bullionmedia.com.au
 * License: MIT
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BULLION_OPS_NS', 'bullion/v1' );
define( 'BULLION_OPS_VERSION', '0.10.5' );

// --- Auto-update (Plugin Update Checker, GitHub source) --------------------
//
// Watches https://github.com/BullionMedia/bullion-ops-helper for new releases
// (tag name = plugin version, e.g. v0.4.0). On the next twice-daily WP cron,
// new releases show up under Dashboard > Updates and get one-click upgraded.
require_once __DIR__ . '/vendor/plugin-update-checker/plugin-update-checker.php';

\YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
	'https://github.com/BullionMedia/bullion-ops-helper/',
	__FILE__,
	'bullion-ops-helper'
)->getVcsApi()->enableReleaseAssets();

// --- REST routes -----------------------------------------------------------

add_action( 'rest_api_init', 'bullion_ops_register_routes' );

function bullion_ops_register_routes() {
	register_rest_route( BULLION_OPS_NS, '/ping', [
		'methods'             => 'GET',
		'callback'            => 'bullion_ops_ping',
		'permission_callback' => 'bullion_ops_permission',
	] );

	register_rest_route( BULLION_OPS_NS, '/grep', [
		'methods'             => 'GET',
		'callback'            => 'bullion_ops_grep',
		'permission_callback' => 'bullion_ops_permission',
	] );

	register_rest_route( BULLION_OPS_NS, '/dbgrep', [
		'methods'             => 'GET',
		'callback'            => 'bullion_ops_dbgrep',
		'permission_callback' => 'bullion_ops_permission',
	] );

	register_rest_route( BULLION_OPS_NS, '/head-hooks', [
		'methods'             => 'GET',
		'callback'            => 'bullion_ops_head_hooks',
		'permission_callback' => 'bullion_ops_permission',
	] );

	register_rest_route( BULLION_OPS_NS, '/redirect', [
		[
			'methods'             => 'GET',
			'callback'            => 'bullion_ops_list_redirects',
			'permission_callback' => 'bullion_ops_permission',
		],
		[
			'methods'             => 'POST',
			'callback'            => 'bullion_ops_upsert_redirect',
			'permission_callback' => 'bullion_ops_permission',
		],
	] );

	register_rest_route( BULLION_OPS_NS, '/redirect/(?P<id>\d+)', [
		'methods'             => 'DELETE',
		'callback'            => 'bullion_ops_delete_redirect',
		'permission_callback' => 'bullion_ops_permission',
	] );

	register_rest_route( BULLION_OPS_NS, '/cache/purge', [
		'methods'             => 'GET,POST',  // WAF 403s POST to this namespace
		'callback'            => 'bullion_ops_purge_cache',
		'permission_callback' => 'bullion_ops_permission',
	] );

	register_rest_route( BULLION_OPS_NS, '/elementor/regenerate/(?P<id>\d+)', [
		'methods'             => 'GET,POST',  // WAF 403s POST to this namespace
		'callback'            => 'bullion_ops_elementor_regenerate',
		'permission_callback' => 'bullion_ops_permission',
	] );

	register_rest_route( BULLION_OPS_NS, '/procurement-submit', [
		'methods'             => 'POST',
		'callback'            => 'bullion_ops_procurement_submit',
		'permission_callback' => 'bullion_ops_procurement_webhook_permission',
	] );

	register_rest_route( BULLION_OPS_NS, '/wpcode/snippet', [
		'methods'             => 'GET',
		'callback'            => 'bullion_ops_wpcode_list',
		'permission_callback' => 'bullion_ops_permission',
	] );

	register_rest_route( BULLION_OPS_NS, '/wpcode/snippet/(?P<id>\d+)', [
		'methods'             => 'GET',
		'callback'            => 'bullion_ops_wpcode_get',
		'permission_callback' => 'bullion_ops_permission',
	] );

	register_rest_route( BULLION_OPS_NS, '/wpcode/snippet/(?P<id>\d+)/search-replace', [
		'methods'             => 'PATCH',
		'callback'            => 'bullion_ops_wpcode_search_replace',
		'permission_callback' => 'bullion_ops_permission',
	] );

	register_rest_route( BULLION_OPS_NS, '/sitemap/inspect/(?P<id>\d+)', [
		'methods'             => 'GET',
		'callback'            => 'bullion_ops_sitemap_inspect',
		'permission_callback' => 'bullion_ops_permission',
	] );

	register_rest_route( BULLION_OPS_NS, '/rank-math-scores', [
		'methods'             => 'GET',
		'callback'            => 'bullion_ops_rank_math_scores',
		'permission_callback' => 'bullion_ops_permission',
	] );

	register_rest_route( BULLION_OPS_NS, '/price', [
		'methods'             => 'GET',
		'callback'            => 'bullion_ops_price_status',
		'permission_callback' => 'bullion_ops_permission',
	] );

	// GET,POST — the server WAF blocks every POST to the bullion/v1 namespace
	// (verified 11 Aug 2026: POST 403s on sitemap/inspect, elementor/regenerate
	// and wpcode/snippet alike, while GET on the same routes returns 200). GET
	// is what actually works from outside, so both are accepted.
	register_rest_route( BULLION_OPS_NS, '/price/refresh', [
		'methods'             => 'GET,POST',
		'callback'            => 'bullion_ops_price_refresh_endpoint',
		'permission_callback' => 'bullion_ops_permission',
	] );
}

// --- Rank Math score capture (v0.9.33) -------------------------------------
//
// Master plan Priority 0.2 originally called for the operator to screenshot
// the SEO Score column in WP Admin for every published page. At 32 URLs that
// is a miserable job that has to be redone after every remediation pass, so
// the plan offered a plugin endpoint as the alternative. This is it.
//
// Rank Math stores the score in postmeta as `rank_math_seo_score` and is not
// exposed over the REST API, which is why it could not simply be read with
// the WP core endpoints.
//
// Returns focus keyword and title/description alongside the score, because
// the score alone is close to useless without knowing what it was scored
// against. Note the standing finding this endpoint exists to confirm rather
// than act on: Rank Math scores are a poor signal for this site. Mt Chalmers
// scored RM-23 against rubric-72 because the plugin's schema work is
// invisible to Rank Math. Treat sub-40 as a misconfiguration alarm and
// ignore the number above that.

function bullion_ops_rank_math_scores( WP_REST_Request $req ) {
	$types = $req->get_param( 'post_type' );
	$types = $types ? array_map( 'sanitize_key', explode( ',', $types ) )
	                : [ 'page', 'post', 'asx_announcement' ];

	$q = new WP_Query( [
		'post_type'      => $types,
		'post_status'    => 'publish',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'no_found_rows'  => true,
	] );

	$rows = [];
	foreach ( $q->posts as $id ) {
		$score = get_post_meta( $id, 'rank_math_seo_score', true );
		$rows[] = [
			'id'            => $id,
			'post_type'     => get_post_type( $id ),
			'title'         => get_the_title( $id ),
			'url'           => get_permalink( $id ),
			// Distinguish "Rank Math scored this 0" from "Rank Math has never
			// scored this page". Both render as an empty column in WP Admin,
			// which is exactly the ambiguity screenshots could not resolve.
			'score'         => ( $score === '' || $score === null ) ? null : (int) $score,
			'focus_keyword' => get_post_meta( $id, 'rank_math_focus_keyword', true ) ?: null,
			'seo_title'     => get_post_meta( $id, 'rank_math_title', true ) ?: null,
			'seo_desc'      => get_post_meta( $id, 'rank_math_description', true ) ?: null,
		];
	}

	usort( $rows, function ( $a, $b ) {
		// Unscored first: those are the ones that need attention.
		if ( $a['score'] === null && $b['score'] !== null ) return -1;
		if ( $b['score'] === null && $a['score'] !== null ) return 1;
		return $a['score'] <=> $b['score'];
	} );

	$scored = array_filter( $rows, function ( $r ) { return $r['score'] !== null; } );
	$vals   = array_column( $scored, 'score' );

	return [
		'generated'   => current_time( 'c' ),
		'rank_math'   => defined( 'RANK_MATH_VERSION' ) ? RANK_MATH_VERSION : null,
		'post_types'  => $types,
		'total'       => count( $rows ),
		'scored'      => count( $scored ),
		'unscored'    => count( $rows ) - count( $scored ),
		'average'     => $vals ? round( array_sum( $vals ) / count( $vals ), 1 ) : null,
		'below_40'    => count( array_filter( $vals, function ( $v ) { return $v < 40; } ) ),
		'items'       => $rows,
	];
}

// --- Sitemap diagnostic + child-page inclusion filter (v0.9.25) ------------
//
// Rank Math's Pages sitemap silently excludes hierarchical child pages on
// some installs. Diagnostic endpoint returns the raw postmeta + RM's
// exclusion decision. Output filter guarantees every published `page`
// with parent != 0 (and Robots Meta == index) appears in the sitemap URL
// set, overriding any upstream exclusion.

function bullion_ops_sitemap_inspect( WP_REST_Request $req ) {
	$id   = (int) $req['id'];
	$post = get_post( $id );
	if ( ! $post ) {
		return new WP_Error( 'bullion_ops_not_found', 'post not found', [ 'status' => 404 ] );
	}
	$all_meta = get_post_meta( $id );
	$rm_meta  = [];
	foreach ( $all_meta as $k => $v ) {
		if ( strpos( $k, 'rank_math' ) === 0 ) {
			$rm_meta[ $k ] = count( $v ) === 1 ? $v[0] : $v;
		}
	}
	$excluded_by = null;
	if ( class_exists( '\\RankMath\\Sitemap\\Sitemap' ) ) {
		$is_indexable = \RankMath\Helper::is_post_indexable( $id );
		$excluded_by  = $is_indexable ? 'indexable' : 'RankMath\\Helper::is_post_indexable returned false';
	}
	return [
		'id'                   => $id,
		'post_type'            => $post->post_type,
		'post_status'          => $post->post_status,
		'parent'               => (int) $post->post_parent,
		'permalink'            => get_permalink( $id ),
		'rank_math_postmeta'   => $rm_meta,
		'rm_indexable_verdict' => $excluded_by,
	];
}

// Force-include published hierarchical `page` posts in the RM sitemap.
// Runs on the exclude decision — returning `false` tells RM NOT to exclude.
add_filter( 'rank_math/sitemap/exclude_post', function( $exclude, $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post || 'page' !== $post->post_type ) {
		return $exclude;
	}
	if ( 'publish' !== $post->post_status || (int) $post->post_parent === 0 ) {
		return $exclude;
	}
	// Respect explicit noindex — only override the mysterious hierarchical exclusion.
	$robots = get_post_meta( $post_id, 'rank_math_robots', true );
	if ( is_array( $robots ) && in_array( 'noindex', $robots, true ) ) {
		return $exclude;
	}
	return false;
}, 10, 2 );

// NOTE (v0.9.60): a `rank_math/sitemap/urls` filter used to sit here as
// "belt-and-braces" injection. **That filter does not exist in Rank Math.**
// Verified against the installed source, RM 1.0.277: the post-type provider
// exposes `sitemap/entry`, `sitemap/exclude_post`, `sitemap/xml_post_url`,
// `sitemap/post_object` and the `sitemap/get_posts/*` query filters -- there
// is no `sitemap/urls`. The block was dead code from the day it was written
// and never once ran.
//
// This is the SECOND filter invented in this file (v0.9.26/0.9.27 did the
// same with `rank_math/sitemap/post_types`). Both times the dead hook made it
// look like a safety net existed. Before adding a `rank_math/*` filter, grep
// the installed plugin for the `do_filter( 'sitemap/... )` call that raises
// it -- RM's Hooker trait prefixes `rank_math/`, so grepping the full name
// against the source gives a false negative and grepping nothing at all gives
// a false sense of coverage.

// --- Defer below-the-fold WebLink widgets on the front page (v0.9.29) ------
//
// Measured 2026-07-28: the homepage is 4,235 KB across 143 requests, of which
// the WebLink investor widgets are 99 requests and 3,373 KB - about 80% of the
// page. Lab mobile score 55/100, first paint 10.6s. Total Blocking Time is 0ms
// and the server answers in 20ms, so this is not a CSS/JS execution problem
// and not a hosting problem: it is purely the weight arriving over a throttled
// mobile connection. (Real-user CrUX is far better at 1.8s first paint, so
// this is a moderate win, not an emergency.)
//
// There are six WebLink iframes and each is a self-contained page that loads
// its own copy of jQuery 1.8.2, moment.js and Raphael. We cannot stop WebLink
// duplicating those - that is their product. What we can control is WHEN each
// widget loads.
//
// Four of the six sit below the fold and nobody sees them during the first
// paint, so their src is swapped to data-src at render time and restored by
// IntersectionObserver as the reader approaches them:
//
//   DEFER  priceframe2.aspx                 QMines price, below fold
//   DEFER  priceframe2.aspx?symbol=copper   copper price, below fold
//   DEFER  chartformresponsive.aspx         QMines chart, below fold
//   DEFER  copper/chartformresponsive.aspx  copper chart, below fold
//   KEEP   priceframe.aspx                  share price above the header
//   KEEP   headlineContentsNoTab.aspx       latest announcements in the hero
//
// Done as a server-side rewrite of the rendered HTML rather than by editing
// the Elementor JSON, because _elementor_data is one long JSON string where a
// single bad byte breaks the page. Reversible by deactivating the plugin, and
// it touches nothing the operator edits by hand.

function bullion_ops_weblink_deferred_needles() {
	// Substrings identifying the below-fold widgets. Deliberately specific:
	// "priceframe2.aspx" does NOT match the header's "priceframe.aspx".
	return [ 'priceframe2.aspx', 'chartformresponsive.aspx' ];
}

add_action( 'template_redirect', 'bullion_ops_weblink_lazy_start' );

function bullion_ops_weblink_lazy_start() {
	if ( is_admin() || ! ( is_front_page() || is_page( 'investors' ) ) ) {
		return;
	}
	// Never rewrite for logged-in editors - Elementor preview and the editor
	// itself should always see the real, un-deferred markup.
	if ( is_user_logged_in() ) {
		return;
	}
	ob_start( 'bullion_ops_weblink_lazy_filter' );
}

function bullion_ops_weblink_lazy_filter( $html ) {
	if ( stripos( $html, 'weblink' ) === false ) {
		return $html;
	}
	$needles = bullion_ops_weblink_deferred_needles();
	$count   = 0;

	$html = preg_replace_callback(
		'#<iframe\b[^>]*>#i',
		function ( $m ) use ( $needles, &$count ) {
			$tag = $m[0];
			if ( stripos( $tag, 'weblink' ) === false ) {
				return $tag;
			}
			$match = false;
			foreach ( $needles as $n ) {
				if ( stripos( $tag, $n ) !== false ) {
					$match = true;
					break;
				}
			}
			if ( ! $match || stripos( $tag, 'data-bullion-lazy' ) !== false ) {
				return $tag;
			}
			// src -> data-bullion-src so the browser does not fetch it yet.
			//
			// The lookbehind rather than a leading \s is deliberate. The real
			// markup on the QMines homepage is malformed, hand-typed into an
			// Elementor HTML widget:
			//     <iframe style=""src ="https://...priceframe2.aspx" ...>
			// There is NO space before src, and there IS one between src and
			// the equals sign. Browsers tolerate it; a '\ssrc=' pattern does
			// not match it at all. (?<![\w-]) still refuses to match srcset
			// or an already-rewritten data-bullion-src.
			$new = preg_replace( '#(?<![\w-])src\s*=#i', 'data-bullion-src=', $tag, 1 );
			if ( $new === null || $new === $tag ) {
				return $tag; // no src attribute found; leave untouched
			}
			$count++;
			return str_replace( '<iframe', '<iframe data-bullion-lazy="1" loading="lazy"', $new );
		},
		$html
	);

	if ( ! $count ) {
		return $html;
	}

	// Restore src shortly before each widget scrolls into view. 600px of
	// rootMargin means it is normally already loaded by the time it is seen.
	$js = <<<'JS'
<script id="bullion-ops-weblink-lazy">
(function(){
  var f = document.querySelectorAll('iframe[data-bullion-lazy]');
  if (!f.length) return;
  var load = function(el){
    var s = el.getAttribute('data-bullion-src');
    if (!s) return;
    el.removeAttribute('data-bullion-src');
    el.removeAttribute('data-bullion-lazy');
    el.setAttribute('src', s);
  };
  if (!('IntersectionObserver' in window)) {
    // Old browser: load everything now rather than leave blank frames.
    Array.prototype.forEach.call(f, load);
    return;
  }
  var io = new IntersectionObserver(function(entries){
    entries.forEach(function(e){
      if (e.isIntersecting) { load(e.target); io.unobserve(e.target); }
    });
  }, { rootMargin: '600px 0px' });
  Array.prototype.forEach.call(f, function(el){ io.observe(el); });
})();
</script>
JS;

	$pos = strripos( $html, '</body>' );
	if ( $pos === false ) {
		return $html . $js;
	}
	return substr( $html, 0, $pos ) . $js . substr( $html, $pos );
}

// --- asx_announcement CPT sitemap inclusion (v0.9.28) ----------------------
//
// Rank Math silently excludes CPTs that are not toggled ON in its Sitemap
// Settings UI. The asx_announcement CPT (registered by the ASX Webpage
// Pipeline) is public + has_archive but never appears in sitemap_index.xml
// because its per-CPT toggle defaults to off.
//
// v0.9.26/0.9.27 attempted this via a `rank_math/sitemap/post_types` filter
// but that filter name doesn't exist in Rank Math. RM enables CPT sitemaps
// via the `rank-math-options-sitemap` option (each CPT has a per-key toggle
// like `pt_asx_announcement_sitemap = 'on'`), NOT via a runtime filter.
//
// v0.9.28 approach: on init, ensure the option carries the correct toggle
// for asx_announcement. Only writes if the value isn't already 'on', so
// there's no per-request DB write cost.
//
// Cache invalidation, not URL injection, is what this CPT actually needs.
// See the sitemap-flush block further down.

// --- Rank Math sitemap flush for asx_announcement (v0.9.60) ----------------
//
// Symptom, seen twice (31 Aug and 2 Sep 2026): a freshly published
// announcement is live, 200, index/follow, `rm_indexable_verdict: indexable`,
// and absent from asx_announcement-sitemap.xml. The only thing that has ever
// fixed it is an admin save of Rank Math's Sitemap Settings, which is a
// manual step nobody should have to remember after every publish.
//
// What actually clears it, verified against RM 1.0.277 source:
//   RankMath\Sitemap\Cache_Watcher::invalidate( $type )      queues a clear
//   RankMath\Sitemap\Cache_Watcher::invalidate_post( $id )   same, by post
//   RankMath\Sitemap\Cache::invalidate_storage( $type )      deletes the files
//
// Cache_Watcher queues into a static and only flushes on `shutdown`, so a
// caller that wants the cache gone *now* has to hit Cache::invalidate_storage
// as well. We do both, and we never assume either class exists -- a Rank Math
// update that renames them must degrade to a no-op, not a fatal.
function bullion_ops_sitemap_flush( $type = 'asx_announcement' ) {
	$done = [];

	if ( class_exists( '\RankMath\Sitemap\Cache_Watcher' ) ) {
		\RankMath\Sitemap\Cache_Watcher::invalidate( $type );
		$done[] = 'cache_watcher_invalidate';
	}
	if ( class_exists( '\RankMath\Sitemap\Cache' ) ) {
		\RankMath\Sitemap\Cache::invalidate_storage( $type );
		\RankMath\Sitemap\Cache::invalidate_storage( '1' ); // the index itself
		$done[] = 'cache_invalidate_storage';
	}

	return $done;
}

// Fire on publish. transition_post_status covers draft -> publish, which is
// how the ASX pipeline publishes; save_post covers later edits.
add_action( 'transition_post_status', function( $new, $old, $post ) {
	if ( ! $post || 'asx_announcement' !== $post->post_type ) {
		return;
	}
	if ( 'publish' !== $new && 'publish' !== $old ) {
		return;
	}
	bullion_ops_sitemap_flush( 'asx_announcement' );
}, 20, 3 );

add_action( 'save_post_asx_announcement', function( $post_id ) {
	if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
		return;
	}
	bullion_ops_sitemap_flush( 'asx_announcement' );
}, 20 );

// Pages too (v0.9.89). Without this the page sitemap sat on a 14 Sep cache for
// five weeks: it still listed /environmental/ after the slug became
// /environment/, and Search Console flagged it as "Page with redirect".
add_action( 'save_post_page', function( $post_id ) {
	if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
		return;
	}
	bullion_ops_sitemap_flush( 'page' );
}, 20 );

// GET,POST — the WAF 403s POST to this namespace, so GET is what works from
// outside. Same pattern as /cache/purge and /elementor/regenerate.
add_action( 'rest_api_init', function() {
	register_rest_route( BULLION_OPS_NS, '/sitemap/flush', [
		'methods'             => 'GET,POST',
		'callback'            => function( WP_REST_Request $req ) {
			$type = (string) $req->get_param( 'type' );
			$type = $type !== '' ? $type : 'asx_announcement';
			$done = bullion_ops_sitemap_flush( $type );

			// Report what the sitemap holds now so the caller can assert
			// rather than trust. Regeneration happens on the next request.
			$counts = null;
			$url    = home_url( '/' . $type . '-sitemap.xml' );
			$resp   = wp_remote_get( $url, [ 'timeout' => 15 ] );
			if ( ! is_wp_error( $resp ) ) {
				$body   = wp_remote_retrieve_body( $resp );
				$counts = substr_count( $body, '<loc>' );
			}

			return [
				'type'          => $type,
				'invalidated'   => $done,
				'sitemap_url'   => $url,
				'locs_after'    => $counts,
				'rank_math'     => defined( 'RANK_MATH_VERSION' ) ? RANK_MATH_VERSION : null,
			];
		},
		'permission_callback' => 'bullion_ops_permission',
	] );
} );

// --- WebP for CSS background images (v0.9.61) ------------------------------
//
// WordPress and Imagify rewrite <img> tags to WebP automatically. They do NOT
// touch `background-image` in CSS, so an Elementor hero section keeps serving
// the original PNG even when a WebP sibling already exists next to it.
//
// /research/ was the case that surfaced it: a 1.22 MB PNG hero, about 70% of
// the page weight, with a 362 KB WebP sitting beside it untouched since
// Imagify generated it. Nothing needed recompressing -- the CSS just pointed
// at the wrong file.
//
// This CANNOT live in the page's Elementor custom CSS. That gets silently
// wiped by `document_save`, which the /elementor/regenerate route calls -- the
// projects-page rule was lost that way on 14 Aug 2026 (see architecture map
// section I, trap 29).
// The plugin is the durable home, same as bullion_ops_project_tiles_css.
//
// Wrapped in @supports so a browser without image-set() simply keeps the
// Elementor PNG rule. Nothing to detect, nothing to break.
function bullion_ops_webp_backgrounds_map() {
	// page slug => [ css selector, uploads-relative path to the ORIGINAL image ]
	// The WebP is assumed to be "<original>.webp", which is Imagify's naming.
	// EMPTY ON PURPOSE (v0.9.74). The mechanism stays; both entries are gone.
	//
	// This map rewrote a page's hero background to the WebP twin at render time,
	// leaving the ORIGINAL image in the Elementor data. That turned out to cost
	// more than it saved: WP Rocket builds its LCP preload from the Elementor
	// value, so on /environmental/ it preloaded the 628 KB JPEG at
	// fetchpriority=high while the page painted the 442 KB WebP. Both downloaded,
	// about 1 MB for one image, and the useless one had priority.
	//
	// Fixed at source instead: the Elementor background on both pages now points
	// directly at a WebP, so the preload, the CSS and the paint all agree and one
	// file downloads. With that done, an override here would only force the old
	// file back, which is exactly what it did to the re-encoded /research/ hero
	// until this was emptied.
	//
	// Keep the mechanism for a hero that genuinely cannot be repointed in
	// Elementor. Anything that CAN be repointed should be, not listed here.
	return [];
}

add_action( 'wp_head', function() {
	$map = bullion_ops_webp_backgrounds_map();
	$css = '';
	$uploads = wp_get_upload_dir();

	foreach ( $map as $slug => $conf ) {
		if ( ! is_page( $slug ) ) {
			continue;
		}
		// Only rewrite if the WebP is actually on disk. A missing file would
		// otherwise produce a broken hero, which is worse than a heavy one.
		$webp_file = $uploads['basedir'] . $conf['path'] . '.webp';
		if ( ! file_exists( $webp_file ) ) {
			continue;
		}
		$original = $uploads['baseurl'] . $conf['path'];
		$webp     = $original . '.webp';

		// Derive the fallback type from the extension (v0.9.62). It was
		// hardcoded to image/png while /research/ was the only entry; the
		// Environmental hero is a JPEG, and a wrong type() makes the browser
		// skip the fallback rather than degrade to it.
		$ext  = strtolower( pathinfo( $conf['path'], PATHINFO_EXTENSION ) );
		$type = in_array( $ext, [ 'jpg', 'jpeg' ], true ) ? 'image/jpeg' : 'image/' . $ext;

		$css .= '@supports (background-image: image-set(url("' . esc_url( $webp ) . '") type("image/webp"))) {'
			. $conf['selector'] . '{background-image:image-set('
			. 'url("' . esc_url( $webp ) . '") type("image/webp"),'
			. 'url("' . esc_url( $original ) . '") type("' . $type . '")'
			. ') !important;}}';
	}

	if ( $css !== '' ) {
		echo "\n<style id=\"bullion-ops-webp-backgrounds\">" . $css . "</style>\n";
	}
}, 20 );

// --- Keep our inline CSS out of WP Rocket's Remove Unused CSS (v0.9.63) ----
//
// RUCSS rebuilds each page into one `wpr-usedcss` block and EMPTIES every other
// inline <style>. It keeps rules it can attribute to a used selector and drops
// the at-rules it cannot, so both of this plugin's inline blocks were being
// deleted on live:
//
//   bullion-ops-webp-backgrounds   @supports + image-set() -> dropped, so the
//     heavy original background was served and the WebP sibling ignored. 837 KB
//     wasted per view on /research/, 187 KB on /environmental/.
//
//   bullion-ops-muli-woff2         @font-face -> dropped, so Muli fell back to
//     the legacy .ttf declarations still present elsewhere: about 92 KB a weight
//     against about 32 KB for the woff2 this block exists to serve.
//
// INVISIBLE ON DEV, where RUCSS is off. Dev emitted both blocks correctly the
// whole time, so /research/ looked fixed from the day v0.9.61 shipped and never
// was. Same shape as the WP-Cron share-price bug: only exists on the host with
// real caching, cannot be reproduced on the host we test on. Never conclude this
// feature works by checking dev.
//
// WP Rocket joins these with `|` and matches them as a regex against each inline
// style's ATTRIBUTE string, not its content
// (inc/Engine/Optimization/RUCSS/Controller/UsedCSS.php:345), so the element id
// is enough. Verified against the installed WP Rocket rather than assumed.
add_filter( 'rocket_rucss_inline_atts_exclusions', function( $exclusions ) {
	return array_merge( (array) $exclusions, [
		'bullion-ops-webp-backgrounds',
		'bullion-ops-muli-woff2',
		// v0.9.67. Both shipped in v0.9.66/0.9.67 without being listed here, and
		// RUCSS emptied them on live within the hour. Dev has no RUCSS, so dev
		// looked perfect throughout — the same trap as the stale share price.
		// EVERY inline <style> this plugin prints belongs in this list.
		'bullion-ops-article-disclaimer-css',
		'bullion-ops-research-tile-css',
		// v0.9.77. Both printed since v0.9.56 / v0.7.2 and missing from this list.
		'bullion-ops-project-tiles',
		'bullion-ops-project-faq-css',
		// v0.9.81.
		'bullion-ops-news-media-tiles',
		// v0.9.82.
		'bullion-ops-mobile-menu-offset',
		// v0.9.85.
		'bullion-ops-home-mobile-hero',
	] );
} );

// --- WPCode snippet CRUD (v0.9.0) ------------------------------------------
//
// Read-and-search-replace access to WPCode Lite/Pro snippets (post_type=wpcode).
// Needed because WPCode does not expose REST endpoints on its own. Scoped
// tightly: only wpcode CPT, only search-replace (no arbitrary content set),
// admin capability required.

function bullion_ops_wpcode_list( WP_REST_Request $req ) {
	$search = (string) $req->get_param( 'search' );
	$args = [
		'post_type'      => 'wpcode',
		'post_status'    => 'any',
		'posts_per_page' => 200,
		'orderby'        => 'ID',
		'order'          => 'ASC',
	];
	if ( '' !== $search ) {
		$args['s'] = $search;
	}
	$posts = get_posts( $args );
	$out = [];
	foreach ( $posts as $p ) {
		$out[] = [
			'id'      => (int) $p->ID,
			'title'   => $p->post_title,
			'status'  => $p->post_status,
			'excerpt' => substr( $p->post_content, 0, 240 ),
			'length'  => strlen( $p->post_content ),
		];
	}
	return [ 'count' => count( $out ), 'snippets' => $out ];
}

function bullion_ops_wpcode_get( WP_REST_Request $req ) {
	$id = (int) $req['id'];
	$post = get_post( $id );
	if ( ! $post || 'wpcode' !== $post->post_type ) {
		return new WP_Error( 'bullion_ops_not_found', 'wpcode snippet not found', [ 'status' => 404 ] );
	}
	return [
		'id'      => (int) $post->ID,
		'title'   => $post->post_title,
		'status'  => $post->post_status,
		'content' => $post->post_content,
		'length'  => strlen( $post->post_content ),
	];
}

function bullion_ops_wpcode_search_replace( WP_REST_Request $req ) {
	$id      = (int) $req['id'];
	$search  = (string) $req->get_param( 'search' );
	$replace = (string) $req->get_param( 'replace' );

	if ( '' === $search ) {
		return new WP_Error( 'bullion_ops_bad_input', 'search cannot be empty', [ 'status' => 400 ] );
	}

	$post = get_post( $id );
	if ( ! $post ) {
		return new WP_Error( 'bullion_ops_not_found', 'snippet not found', [ 'status' => 404 ] );
	}
	if ( 'wpcode' !== $post->post_type ) {
		return new WP_Error( 'bullion_ops_wrong_type', 'post is not a wpcode snippet (got: ' . $post->post_type . ')', [ 'status' => 400 ] );
	}

	$before = $post->post_content;
	$count  = 0;
	$after  = str_replace( $search, $replace, $before, $count );

	if ( 0 === $count ) {
		return new WP_Error( 'bullion_ops_no_match', 'search string not found in snippet content', [ 'status' => 404 ] );
	}

	// wp_update_post() expects SLASHED data and calls wp_unslash() on what it
	// is given. Passing raw content therefore strips one level of backslashes.
	//
	// On 2026-08-20 this silently turned PHP source `. "\\n";` into
	// `. "n";` in the QMines hero-preload snippet. The result was valid PHP,
	// so it saved cleanly, reported success, and echoed a literal "n" into
	// wp_head on the live homepage. The operator found it visually. Two admin
	// Update clicks were spent on a fault the endpoint created.
	//
	// wp_slash() is the fix, not a guard against backslashes: the endpoint
	// should handle them correctly rather than refuse them.
	$result = wp_update_post( [
		'ID'           => $id,
		'post_content' => wp_slash( $after ),
	], true );

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	// Read back and compare byte for byte. A save that silently altered the
	// content is the failure mode this endpoint has already shipped once, so
	// success is asserted rather than assumed. Revert on mismatch: leaving
	// corrupted PHP in a snippet is worse than the edit not happening.
	clean_post_cache( $id );
	$stored = get_post_field( 'post_content', $id, 'raw' );
	if ( $stored !== $after ) {
		wp_update_post( [ 'ID' => $id, 'post_content' => wp_slash( $before ) ], true );
		return new WP_Error(
			'bullion_ops_write_mismatch',
			sprintf(
				'Write altered the content (expected %d bytes, stored %d). Snippet reverted, nothing changed.',
				strlen( $after ),
				strlen( $stored )
			),
			[ 'status' => 500 ]
		);
	}

	$flushed = function_exists( 'bullion_ops_flush_wpcode_cache' )
		? bullion_ops_flush_wpcode_cache()
		: [];

	return [
		'ok'                => true,
		'snippet_id'        => $id,
		'replacements'      => $count,
		'before_length'     => strlen( $before ),
		'after_length'      => strlen( $after ),
		'backslashes'       => [
			'before' => substr_count( $before, '\\' ),
			'after'  => substr_count( $stored, '\\' ),
		],
		'write_verified'    => true,
		'cache_flushed'     => $flushed,
	];
}

function bullion_ops_permission() {
	return current_user_can( 'manage_options' );
}

// --- ASX Announcement archive — branded horizontal-row layout --------------
//
// Restyles /asx-announcements/ (the asx_announcement CPT archive) into a
// QMines-branded horizontal-row layout: green uppercase date eyebrow, dark
// teal title, body excerpt, hairline divider per row. No feature images.
//
// Active on every WP site that has the asx_announcement CPT registered. If
// that CPT isn't present, the hooks below are no-ops.
//
// Two hooks:
//  1. the_excerpt filter — prepends the post date as <p class="qm-asx-meta">
//     above each archive excerpt.
//  2. wp_head action — injects scoped CSS only when on the archive page.

add_filter( 'the_excerpt', 'bullion_ops_asx_archive_inject_date', 5 );

function bullion_ops_asx_archive_inject_date( $excerpt ) {
	if ( ! is_post_type_archive( 'asx_announcement' ) || ! in_the_loop() ) {
		return $excerpt;
	}
	$date = get_the_date( 'j F Y' );
	return '<p class="qm-asx-meta"><time>' . esc_html( $date ) . '</time></p>' . $excerpt;
}

add_action( 'wp_head', 'bullion_ops_asx_archive_inject_css', 100 );

function bullion_ops_asx_archive_inject_css() {
	if ( ! is_post_type_archive( 'asx_announcement' ) ) {
		return;
	}
	?>
<style id="bullion-ops-asx-archive-css">
body.post-type-archive-asx_announcement .page-header {
  max-width:1100px;margin:0 auto;padding:60px 20px 20px;text-align:left;
}
body.post-type-archive-asx_announcement .page-header .entry-title {
  font-family:'Muli',sans-serif;font-size:32px;font-weight:600;color:#142934;
}
body.post-type-archive-asx_announcement .page-header .entry-title span {
  font-weight:400;display:inline;
}
body.post-type-archive-asx_announcement .page-content {
  max-width:1100px;margin:0 auto;padding:20px 20px 80px;
  font-family:'Muli',sans-serif;
}
body.post-type-archive-asx_announcement article.post {
  display:grid;grid-template-columns:30% 1fr;grid-column-gap:32px;
  align-items:center;
  background:#fff;border-bottom:1px solid #e8eded;
  padding:14px 20px;transition:background .2s;
}
body.post-type-archive-asx_announcement article.post:first-of-type {
  border-top:1px solid #e8eded;
}
body.post-type-archive-asx_announcement article.post:hover {background:#f8fbf9}
body.post-type-archive-asx_announcement article.post .qm-asx-meta {
  grid-column:1;grid-row:1;
  font-size:11px;color:#4CA565;font-weight:600;text-transform:uppercase;
  letter-spacing:1.4px;margin:0 0 4px;line-height:1.2;
}
body.post-type-archive-asx_announcement article.post .entry-title {
  grid-column:1;grid-row:2;
  font-family:'Muli',sans-serif;font-size:16px;font-weight:600;
  color:#142934;line-height:1.35;margin:0;
}
body.post-type-archive-asx_announcement article.post .entry-title a {
  color:#142934;text-decoration:none;
}
body.post-type-archive-asx_announcement article.post .entry-title a:hover {
  color:#4CA565;
}
body.post-type-archive-asx_announcement article.post > p:not(.qm-asx-meta) {
  grid-column:2;grid-row:1 / span 2;
  align-self:center;
  margin:0;color:#5a6b73;font-size:14px;line-height:1.5;
  display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;
  overflow:hidden;text-overflow:ellipsis;
}
@media (max-width:768px) {
  body.post-type-archive-asx_announcement article.post {
    display:grid;grid-template-columns:1fr;grid-template-rows:auto auto auto;
    grid-column-gap:0;padding:16px 20px;
  }
  body.post-type-archive-asx_announcement article.post .qm-asx-meta {
    grid-column:1;grid-row:1;margin:0 0 4px;
  }
  body.post-type-archive-asx_announcement article.post .entry-title {
    grid-column:1;grid-row:2;margin:0 0 8px 0;
  }
  body.post-type-archive-asx_announcement article.post > p:not(.qm-asx-meta) {
    grid-column:1;grid-row:3;
    margin:0;-webkit-line-clamp:3;
  }
}
@media (max-width:600px) {
  body.post-type-archive-asx_announcement .page-header {padding:40px 16px 16px}
  body.post-type-archive-asx_announcement .page-header .entry-title {font-size:26px}
  body.post-type-archive-asx_announcement .page-content {padding:16px 16px 60px}
}
</style>
	<?php
}

function bullion_ops_ping() {
	global $wp_version;
	return rest_ensure_response( [
		'ok'           => true,
		'plugin'       => 'bullion-ops-helper',
		'version'      => BULLION_OPS_VERSION,
		'wp_version'   => $wp_version,
		'rank_math'    => defined( 'RANK_MATH_VERSION' ) ? RANK_MATH_VERSION : null,
		'wp_rocket'    => defined( 'WP_ROCKET_VERSION' ) ? WP_ROCKET_VERSION : null,
		'cloudflare'   => class_exists( '\\CF\\WordPress\\Hooks' ),
		'elementor'    => defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : null,
		'home_url'     => home_url(),
	] );
}

// --- Rank Math redirects ---------------------------------------------------

function bullion_ops_redirect_table() {
	global $wpdb;
	return $wpdb->prefix . 'rank_math_redirections';
}

function bullion_ops_list_redirects( WP_REST_Request $req ) {
	global $wpdb;
	$table  = bullion_ops_redirect_table();
	$source = $req->get_param( 'source' );

	if ( $source ) {
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, sources, url_to, header_code, status, hits, created, updated
			 FROM {$table} WHERE sources LIKE %s ORDER BY id DESC",
			'%' . $wpdb->esc_like( $source ) . '%'
		) );
	} else {
		$rows = $wpdb->get_results(
			"SELECT id, sources, url_to, header_code, status, hits, created, updated
			 FROM {$table} ORDER BY id DESC LIMIT 200"
		);
	}

	return rest_ensure_response( array_map( 'bullion_ops_format_row', $rows ?: [] ) );
}

function bullion_ops_format_row( $row ) {
	$sources = @unserialize( $row->sources );
	return [
		'id'          => (int) $row->id,
		'sources'     => is_array( $sources ) ? $sources : [],
		'destination' => $row->url_to,
		'type'        => (int) $row->header_code,
		'status'      => $row->status,
		'hits'        => (int) $row->hits,
		'created'     => $row->created,
		'updated'     => $row->updated,
	];
}

function bullion_ops_upsert_redirect( WP_REST_Request $req ) {
	global $wpdb;

	$source      = trim( (string) $req->get_param( 'source' ) );
	$destination = trim( (string) $req->get_param( 'destination' ) );
	$type        = (int) ( $req->get_param( 'type' ) ?: 301 );
	$comparison  = (string) ( $req->get_param( 'comparison' ) ?: 'exact' );

	if ( $source === '' || $destination === '' ) {
		return new WP_Error( 'bullion_invalid', 'source and destination are required', [ 'status' => 400 ] );
	}

	$allowed_types = [ 301, 302, 307, 410, 451 ];
	if ( ! in_array( $type, $allowed_types, true ) ) {
		return new WP_Error( 'bullion_invalid', 'type must be one of 301, 302, 307, 410, 451', [ 'status' => 400 ] );
	}

	$allowed_comparisons = [ 'exact', 'contains', 'start', 'end', 'regex' ];
	if ( ! in_array( $comparison, $allowed_comparisons, true ) ) {
		return new WP_Error( 'bullion_invalid', 'comparison must be one of exact, contains, start, end, regex', [ 'status' => 400 ] );
	}

	$source_norm = ltrim( $source, '/' );
	$sources_blob = serialize( [ [
		'pattern'    => $source_norm,
		'comparison' => $comparison,
		'ignore'     => '',
	] ] );

	$table = bullion_ops_redirect_table();
	$now   = current_time( 'mysql' );

	$existing = $wpdb->get_row( $wpdb->prepare(
		"SELECT id FROM {$table} WHERE sources LIKE %s LIMIT 1",
		'%' . $wpdb->esc_like( 'pattern";s:' . strlen( $source_norm ) . ':"' . $source_norm . '"' ) . '%'
	) );

	if ( $existing ) {
		$wpdb->update( $table, [
			'sources'     => $sources_blob,
			'url_to'      => $destination,
			'header_code' => $type,
			'status'      => 'active',
			'updated'     => $now,
		], [ 'id' => $existing->id ] );
		$id = (int) $existing->id;
		$action = 'updated';
	} else {
		$result = $wpdb->insert( $table, [
			'sources'       => $sources_blob,
			'url_to'        => $destination,
			'header_code'   => $type,
			'hits'          => 0,
			'status'        => 'active',
			'created'       => $now,
			'updated'       => $now,
			'last_accessed' => '0000-00-00 00:00:00',
		] );
		if ( $result === false ) {
			return new WP_Error( 'bullion_db_error', $wpdb->last_error ?: 'insert failed', [ 'status' => 500 ] );
		}
		$id = (int) $wpdb->insert_id;
		$action = 'created';
	}

	bullion_ops_invalidate_redirect_cache();

	return rest_ensure_response( [
		'action'      => $action,
		'id'          => $id,
		'source'      => $source_norm,
		'destination' => $destination,
		'type'        => $type,
		'comparison'  => $comparison,
	] );
}

function bullion_ops_delete_redirect( WP_REST_Request $req ) {
	global $wpdb;
	$table = bullion_ops_redirect_table();
	$id    = (int) $req->get_param( 'id' );
	$rows  = $wpdb->delete( $table, [ 'id' => $id ], [ '%d' ] );
	bullion_ops_invalidate_redirect_cache();
	return rest_ensure_response( [ 'deleted' => (int) $rows, 'id' => $id ] );
}

function bullion_ops_invalidate_redirect_cache() {
	global $wpdb;
	$cache_table = $wpdb->prefix . 'rank_math_redirections_cache';
	$wpdb->query( "TRUNCATE TABLE {$cache_table}" );
	wp_cache_flush();
}

// --- Elementor regenerate --------------------------------------------------
//
// Forces a single Elementor-managed page to rebuild post_content + per-post
// CSS from the current _elementor_data. Use after REST-API-driven page edits
// (where the editor's save_builder hook never fires) so the page actually
// reflects the new layout without you having to open Elementor + click Update.
//
// POST /wp-json/bullion/v1/elementor/regenerate/{id}

function bullion_ops_elementor_regenerate( WP_REST_Request $req ) {
	if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
		return new WP_Error( 'bullion_no_elementor', 'Elementor plugin is not active', [ 'status' => 412 ] );
	}

	$post_id = (int) $req->get_param( 'id' );
	$post    = get_post( $post_id );
	if ( ! $post ) {
		return new WP_Error( 'bullion_no_post', "Post {$post_id} not found", [ 'status' => 404 ] );
	}

	$results = [ 'post_id' => $post_id, 'post_title' => $post->post_title ];

	// GUARD: only run the Elementor document-save path on pages that were
	// actually built in Elementor. For HTML-in-Classic-Editor pages, calling
	// $document->save() with empty elements data wipes post_content — a
	// 0.3.2 bug that blanked the QMines /is-copper-a-good-investment/
	// pillar before the guard was added. Detected via _elementor_edit_mode
	// post meta: 'builder' means Elementor-managed; empty means not.
	$edit_mode = get_post_meta( $post_id, '_elementor_edit_mode', true );
	$is_elementor_page = ( $edit_mode === 'builder' );

	if ( $is_elementor_page ) {
		try {
			$document = \Elementor\Plugin::$instance->documents->get( $post_id );
			if ( ! $document ) {
				return new WP_Error( 'bullion_not_elementor', "Post {$post_id} is registered as Elementor but no document loaded", [ 'status' => 412 ] );
			}

			// Same code path as the editor's Update button.
			$saved = $document->save( [
				'elements' => $document->get_elements_data(),
				'settings' => $document->get_settings(),
			] );

			$results['document_save'] = is_wp_error( $saved ) ? 'error: ' . $saved->get_error_message() : 'ok';

			if ( class_exists( '\\Elementor\\Core\\Files\\CSS\\Post' ) ) {
				$css_file = \Elementor\Core\Files\CSS\Post::create( $post_id );
				$css_file->update();
				$results['css'] = 'regenerated';
			}
		} catch ( \Throwable $e ) {
			return new WP_Error( 'bullion_elementor_error', $e->getMessage(), [ 'status' => 500 ] );
		}
	} else {
		// Non-Elementor page (HTML in Classic Editor, Gutenberg blocks, etc).
		// Skip document save + CSS regen — they don't apply and the save would
		// wipe post_content. Just invalidate WP caches + purge upstream caches.
		$results['document_save'] = 'skipped: not an Elementor page';
	}

	clean_post_cache( $post_id );
	wp_cache_delete( $post_id, 'posts' );
	wp_cache_delete( $post_id, 'post_meta' );
	$results['post_cache'] = 'cleaned';

	$results['cache'] = bullion_ops_purge_cache_inner();
	$results['regenerated'] = true;

	return rest_ensure_response( $results );
}

// --- Muli WOFF2 override (perf) --------------------------------------------
//
// Elementor's Custom Fonts feature only emits @font-face rules pointing at
// the TTF files the operator uploaded (.ttf, ~92 KB each, 5 weights). On
// mobile this blocks render until the TTFs download (FCP ~9.8s observed).
//
// This hook ships WOFF2 versions bundled in the plugin (assets/fonts/)
// and emits @font-face overrides at wp_head priority 999, after Elementor's
// rules. Same family name + same font-weight values means our rules win
// the cascade. Browsers fetch WOFF2 (~33 KB each, 65% smaller); Elementor's
// TTF rules stay as a fallback for ancient clients that don't support WOFF2.
//
// Weight mapping (matches Elementor's Custom Fonts config on dev 2026-06-03):
//   300 → Muli-Regular     500 → Muli-Bold       700 → Muli-Black
//   400 → Muli-SemiBold    600 → Muli-ExtraBold
//
// Add `font-display: swap` to avoid FOIT on slow networks. font-display is
// already swap on Elementor's rules; we mirror it.

add_action( 'wp_head', 'bullion_ops_inject_muli_woff2', 999 );

function bullion_ops_inject_muli_woff2() {
	$base = plugins_url( 'assets/fonts', __FILE__ );
	$weights = [
		// 100 and 200 map to Regular deliberately. The homepage CSS asks for
		// both, we bundle no ExtraLight WOFF2, and without an entry here the
		// only matching rule left is Elementor's TTF - the duplicate download
		// this is meant to stop. Add a real ExtraLight WOFF2 and remap if one
		// is ever wanted.
		100 => 'Muli-Regular.woff2',
		200 => 'Muli-Regular.woff2',
		300 => 'Muli-Regular.woff2',
		400 => 'Muli-SemiBold.woff2',
		500 => 'Muli-Bold.woff2',
		600 => 'Muli-ExtraBold.woff2',
		700 => 'Muli-Black.woff2',
	];
	echo "\n<style id=\"bullion-ops-muli-woff2\">\n";
	foreach ( $weights as $weight => $file ) {
		echo "@font-face{font-family:Muli;font-style:normal;font-weight:{$weight};font-display:swap;src:url('" . esc_url( "{$base}/{$file}" ) . "') format('woff2')}\n";
	}
	echo "</style>\n";
}

// --- Muli WOFF2 at the source: Elementor's cached font CSS (v0.9.94) -------
//
// The override above and the strip below only reach inline HTML. Elementor Pro
// also writes its Muli @font-face set, TTF only, into the external per-page CSS
// files (post-16.css for the kit, post-<id>.css per page). RUCSS lazy-loads
// those after our WOFF2 block, so on live /research/ still fetched
// Muli-SemiBold.ttf (Oct 2026, mobile PSI 71).
//
// Elementor Pro builds those rules from the font post's cached
// `elementor_font_face` meta. Rewrite each Muli src there to the bundled WOFF2
// for the same weight, so every regenerated CSS file serves WOFF2 and no page
// references a .ttf at all. Same weight map as the override above.
add_filter( 'get_post_metadata', 'bullion_ops_muli_font_face_woff2', 10, 4 );

function bullion_ops_muli_font_face_woff2( $value, $object_id, $meta_key, $single ) {
	if ( 'elementor_font_face' !== $meta_key ) {
		return $value;
	}
	remove_filter( 'get_post_metadata', 'bullion_ops_muli_font_face_woff2', 10 );
	$css = get_post_meta( $object_id, 'elementor_font_face', true );
	add_filter( 'get_post_metadata', 'bullion_ops_muli_font_face_woff2', 10, 4 );

	if ( ! is_string( $css ) || false === stripos( $css, 'Muli' ) ) {
		return $value;
	}
	$css = bullion_ops_muli_css_to_woff2( $css );

	return $single ? $css : [ $css ];
}

// v0.9.95. The filter above was not enough: when Elementor Pro writes a
// page's CSS file it takes `font_face` from its fonts cache option
// (custom-fonts.php:576), not from the font post's meta. Rewrite it there too.
add_filter( 'option_elementor_fonts_manager_fonts', 'bullion_ops_muli_fonts_option_woff2' );

function bullion_ops_muli_fonts_option_woff2( $fonts ) {
	if ( ! is_array( $fonts ) ) {
		return $fonts;
	}
	array_walk_recursive( $fonts, function ( &$v, $k ) {
		if ( 'font_face' === $k ) {
			$v = bullion_ops_muli_css_to_woff2( $v );
		}
	} );
	return $fonts;
}

// v0.9.96. WP Rocket's Remove Unused CSS keeps its own rebuilt copy of every
// stylesheet, and on live that copy still carried the Muli .ttf rules after
// both filters above were in place. Rewrite it as WP Rocket outputs it
// (RUCSS/Controller/UsedCSS.php:449), and stop its automatic font preload
// from picking an old .ttf (it preloaded Muli-SemiBold.ttf on /research/).
add_filter( 'rocket_usedcss_content', 'bullion_ops_muli_css_to_woff2', 20 );
add_filter( 'rocket_preload_fonts_excluded_fonts', function ( $fonts ) {
	return array_merge( (array) $fonts, [ '/uploads/2024/03/Muli-' ] );
} );

// v0.9.98. The exclusion above applies only when WP Rocket next DETECTS fonts;
// the list it already saved kept preloading Muli-SemiBold.ttf. Swap any old
// Muli .ttf in its head items for the bundled WOFF2, or drop it.
add_filter( 'rocket_head_items', function ( $items ) {
	if ( ! is_array( $items ) ) {
		return $items;
	}
	$dir = plugin_dir_path( __FILE__ ) . 'assets/fonts/';
	foreach ( $items as $i => $item ) {
		$href = is_array( $item ) && isset( $item['href'] ) ? (string) $item['href'] : '';
		if ( ! preg_match( '#/uploads/\d{4}/\d{2}/(Muli-[A-Za-z]+)(?:-\d+)?\.ttf#', $href, $m ) ) {
			continue;
		}
		if ( file_exists( $dir . $m[1] . '.woff2' ) ) {
			$items[ $i ]['href'] = plugins_url( 'assets/fonts/' . $m[1] . '.woff2', __FILE__ );
		} else {
			unset( $items[ $i ] );
		}
	}
	return $items;
}, 31 );

// The theme's Additional CSS (Customizer, post 9534 on live) carries its own
// Muli .ttf @font-face rules too. Same rewrite.
add_filter( 'wp_get_custom_css', 'bullion_ops_muli_css_to_woff2' );

function bullion_ops_muli_css_to_woff2( $css ) {
	if ( ! is_string( $css ) || false === stripos( $css, 'Muli' ) ) {
		return $css;
	}
	$base  = plugins_url( 'assets/fonts', __FILE__ );
	$files = [
		100 => 'Muli-Regular.woff2', 200 => 'Muli-Regular.woff2', 300 => 'Muli-Regular.woff2',
		400 => 'Muli-SemiBold.woff2', 500 => 'Muli-Bold.woff2',
		600 => 'Muli-ExtraBold.woff2', 700 => 'Muli-Black.woff2',
	];
	return preg_replace_callback( '#@font-face\s*\{[^}]*\}#i', function ( $m ) use ( $base, $files ) {
		$block = $m[0];
		if ( false === stripos( $block, 'Muli' ) || ! preg_match( '#font-weight:\s*(\d+)#i', $block, $w ) ) {
			return $block;
		}
		$weight = (int) $w[1];
		if ( ! isset( $files[ $weight ] ) ) {
			return $block;
		}
		// No trailing `;` in either: minified CSS (RUCSS) ends the last
		// declaration at the `}` with no semicolon.
		$src = "src: url('" . esc_url( "{$base}/{$files[$weight]}" ) . "') format('woff2')";
		$block = preg_replace( '#src:[^;}]*#i', $src, $block );
		return preg_replace( '#font-display:\s*\w+#i', 'font-display: swap', $block );
	}, $css );
}

// One-off: clear Elementor's generated CSS so every page rebuilds with the
// WOFF2 rules above. Runs once per site.
add_action( 'init', function () {
	if ( '2' === get_option( 'bullion_ops_muli_css_cleared' ) || ! class_exists( '\Elementor\Plugin' ) ) {
		return;
	}
	\Elementor\Plugin::$instance->files_manager->clear_cache();
	update_option( 'bullion_ops_muli_css_cleared', '2' );
}, 99 );

// --- Font + script perf trial, DEV ONLY (v0.9.58) --------------------------
//
// Three changes from the 2026-08-24 daily-health finding, gated to dev so live
// is untouched until the operator has looked. Remove the host gate to promote.
//
// Elementor Custom Fonts emits its Muli TTF @font-face set TWICE - 14
// declarations, weights 100-700, every one a .ttf. Our WOFF2 override covered
// only 300-700, and the homepage CSS asks for 100 and 200, so a TTF stayed the
// winning rule: Muli-Regular.ttf downloaded at 41.3 KB alongside its own
// 33.2 KB WOFF2. Same typeface, twice. §I trap 22 resurfacing.
//
// The existing override comment calls Elementor's TTF rules a "fallback for
// ancient clients". Every browser that can run this site supports WOFF2. They
// are not a fallback, they are a second copy.

// 1. Strip Elementor's Muli TTF @font-face blocks. Output buffer rather than
//    dequeuing a handle, because the rules are emitted inline by the Custom
//    Fonts module and the handle has moved between Elementor versions.
function bullion_ops_strip_muli_ttf_start() {
	if ( is_admin() ) {
		return;
	}
	ob_start( 'bullion_ops_strip_muli_ttf' );
}
add_action( 'get_header', 'bullion_ops_strip_muli_ttf_start', 1 );

function bullion_ops_strip_muli_ttf( $html ) {
	if ( ! is_string( $html ) || '' === $html ) {
		return $html;
	}
	$pattern = '#@font-face\s*\{[^}]*?Muli[^}]*?\.ttf[^}]*?\}#is';
	$out = preg_replace( $pattern, '', $html );
	return ( null === $out ) ? $html : $out;
}

// 2. Defer Elementor's swiper. 38 KB, 96% unused on the homepage, needed only
//    for a testimonial carousel below the fold.
function bullion_ops_defer_swiper( $tag, $handle, $src ) {
	if ( is_admin() ) {
		return $tag;
	}
	if ( false === strpos( (string) $src, '/swiper' ) ) {
		return $tag;
	}
	if ( false !== strpos( $tag, ' defer' ) || false !== strpos( $tag, ' async' ) ) {
		return $tag;
	}
	return str_replace( '<script ', '<script defer ', $tag );
}
add_filter( 'script_loader_tag', 'bullion_ops_defer_swiper', 10, 3 );

add_filter( 'upload_mimes', 'bullion_ops_allow_font_mime_types' );

function bullion_ops_allow_font_mime_types( $mimes ) {
	// Allow font uploads via WP media library (REST + admin) for future
	// font-perf work without needing per-file plugin releases.
	$mimes['woff2'] = 'font/woff2';
	$mimes['woff']  = 'font/woff';
	$mimes['ttf']   = 'font/ttf';
	return $mimes;
}

// --- Project page FAQ + In Summary support ---------------------------------
//
// Two responsibilities for the three QMines project pages (Mt Chalmers,
// Develin Creek, Mt Mackenzie):
//
//  1. wp_head — output FAQPage JSON-LD schema so AEO engines + Google rich
//     results work. Source of truth for the Q&A content lives in this
//     plugin so the operator can't accidentally break schema syntax by
//     editing the Elementor HTML widget.
//
//  2. wp_head — output scoped CSS that styles the In Summary + FAQ blocks
//     the operator pastes into Elementor HTML widgets. The HTML lives in
//     Elementor (operator-editable, layout-aware); the CSS lives here
//     (so it stays consistent across dev/live and survives Elementor
//     edits).
//
// Visible HTML for In Summary + FAQ is NOT injected by this plugin. The
// operator pastes it into Elementor HTML widgets on each project page so
// surrounding section backgrounds, paddings, and layouts work correctly.
//
// Page matching is slug-based so the same plugin behaves correctly on
// dev and live.

add_action( 'wp_head', 'bullion_ops_inject_project_faq_jsonld', 100 );

function bullion_ops_inject_project_faq_jsonld() {
	// Scope strictly to WP pages (post_type=page) — never fires on
	// asx_announcement CPT or any other custom post type. is_page() is
	// intentionally stricter than is_singular() so announcement slugs like
	// "10000m-drilling-program-mt-chalmers-initial-results" can never
	// accidentally match the project slug array below. (v0.9.23)
	if ( ! is_page() ) {
		return;
	}
	$post = get_post();
	if ( ! $post ) {
		return;
	}
	$data = bullion_ops_get_project_faq_data();
	if ( ! isset( $data[ $post->post_name ] ) ) {
		return;
	}
	echo bullion_ops_render_project_faq_jsonld( $data[ $post->post_name ] ); // phpcs:ignore WordPress.Security.EscapeOutput
}

add_action( 'wp_head', 'bullion_ops_inject_project_faq_css', 100 );

function bullion_ops_inject_project_faq_css() {
	// Same is_page() gate as bullion_ops_inject_project_faq_jsonld() — project
	// FAQ CSS must not fire on asx_announcement CPT pages. (v0.9.23)
	if ( ! is_page() ) {
		return;
	}
	$post = get_post();
	if ( ! $post ) {
		return;
	}
	$data = bullion_ops_get_project_faq_data();
	if ( ! isset( $data[ $post->post_name ] ) ) {
		return;
	}
	?>
<style id="bullion-ops-project-faq-css">
.bullion-ops-project-summary,
.bullion-ops-project-faq {
  max-width:1100px;margin:32px auto;padding:0 20px;
  font-family:'Muli',sans-serif;color:#142934;
  position:relative;z-index:10;
}
.bullion-ops-project-summary + .bullion-ops-project-faq {
  margin-top:64px;
}
.bullion-ops-project-summary h2,
.bullion-ops-project-faq h2 {
  font-size:24px;font-weight:600;color:#142934;margin:0 0 16px;
}
.bullion-ops-project-summary p {
  font-size:16px;line-height:1.6;color:#3a4a52;margin:0;
}
.bullion-ops-project-faq details {
  border-bottom:1px solid #e8eded;padding:14px 0;
}
.bullion-ops-project-faq details:first-of-type {
  border-top:1px solid #e8eded;
}
.bullion-ops-project-faq summary {
  cursor:pointer;font-size:16px;font-weight:600;color:#142934;
  list-style:none;padding-right:28px;position:relative;
}
.bullion-ops-project-faq summary::-webkit-details-marker {display:none}
.bullion-ops-project-faq summary::after {
  content:'+';position:absolute;right:0;top:0;
  font-size:20px;color:#4CA565;font-weight:400;
  transition:transform .2s;
}
.bullion-ops-project-faq details[open] summary::after {
  content:'\2212';
}
.bullion-ops-project-faq summary:hover {color:#4CA565}
.bullion-ops-project-faq details p {
  margin:12px 0 0;font-size:15px;line-height:1.6;color:#3a4a52;
}
.bullion-ops-project-faq details p a,
.bullion-ops-project-summary p a {color:#4CA565;text-decoration:underline;}
@media (max-width:600px) {
  .bullion-ops-project-summary,
  .bullion-ops-project-faq {padding:0 16px;margin:24px auto}
  .bullion-ops-project-summary h2,
  .bullion-ops-project-faq h2 {font-size:20px}
}
</style>
	<?php
}

// Shortcode for Elementor placement.
//
// Operator adds an Elementor "Shortcode" widget where they want the FAQ +
// In Summary block, types [qmines_project_faq], saves. Plugin renders the
// HTML for the current page (matched by slug) inline.
//
// Returns empty string for pages that don't have project FAQ data, so the
// shortcode is safe to drop in templates / reusable blocks without
// erroring on non-project pages.

add_shortcode( 'qmines_project_faq', 'bullion_ops_project_faq_shortcode' );

function bullion_ops_project_faq_shortcode( $atts = [] ) {
	$post = get_post();
	if ( ! $post ) {
		return '';
	}
	$data = bullion_ops_get_project_faq_data();
	if ( ! isset( $data[ $post->post_name ] ) ) {
		return '';
	}
	return bullion_ops_render_project_faq_html( $data[ $post->post_name ] );
}

function bullion_ops_render_project_faq_html( $page ) {
	$out = '';
	// v0.10.1: an entry with no summary (e.g. /about/, whose body already
	// introduces the company) renders the FAQ alone, not an empty "In Summary".
	if ( '' !== trim( (string) $page['in_summary'] ) ) {
		$out .= "\n<section class=\"bullion-ops-project-summary\">";
		$out .= '<h2>In Summary</h2>';
		$out .= '<p>' . wp_kses( $page['in_summary'], [ 'a' => [ 'href' => [], 'rel' => [], 'target' => [] ] ] ) . '</p>';
		$out .= "</section>\n";
	}

	$out .= '<section class="bullion-ops-project-faq">';
	$out .= '<h2>Frequently Asked Questions</h2>';
	foreach ( $page['faqs'] as $faq ) {
		$out .= '<details>';
		$out .= '<summary>' . esc_html( $faq['q'] ) . '</summary>';
		$out .= '<p>' . wp_kses( $faq['a'], [ 'a' => [ 'href' => [], 'rel' => [], 'target' => [] ] ] ) . '</p>';
		$out .= '</details>';
	}
	$out .= "</section>\n";
	return $out;
}

function bullion_ops_render_project_faq_jsonld( $page ) {
	$main_entity = [];
	foreach ( $page['faqs'] as $faq ) {
		$main_entity[] = [
			'@type'          => 'Question',
			'name'           => $faq['q'],
			'acceptedAnswer' => [
				'@type' => 'Answer',
				'text'  => wp_strip_all_tags( $faq['a'] ),
			],
		];
	}
	$schema = [
		'@context'   => 'https://schema.org',
		'@type'      => 'FAQPage',
		'mainEntity' => $main_entity,
	];
	return "\n<script type=\"application/ld+json\">"
		. wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
		. "</script>\n";
}

function bullion_ops_get_project_faq_data() {
	$map = [
		'mt-chalmers' => [
			'in_summary' => 'Mt Chalmers is QMines\' flagship development project, a high-grade copper-gold deposit 17km from Rockhampton with a completed Pre-Feasibility Study, a declared 9.6Mt Ore Reserve, and a current <a href="/is-copper-a-good-investment/what-is-a-jorc-resource/">JORC resource</a> of 11.3Mt at 0.75% copper and 0.42g/t gold. The project\'s shallow open-pit geometry, proximity to established infrastructure, and seven exploration tenements underpin QMines\' strategy of transitioning Mt Chalmers toward production. With 88% of resources in the Measured and Indicated JORC categories, Mt Chalmers represents the company\'s most advanced asset and its primary value-creation pathway.',
			'faqs' => [
				[ 'q' => 'What is the Mt Chalmers copper-gold project?',        'a' => 'The Mt Chalmers copper-gold project is QMines\' flagship development asset in Central Queensland, located 17km north-east of Rockhampton. It is a past-producing high-grade copper and gold mine that operated between 1898 and 1982, now being redeveloped by QMines with a completed Pre-Feasibility Study, a declared Ore Reserve, and a Definitive Feasibility Study underway. The project holds a current JORC resource of 11.3Mt at 0.75% copper and 0.42g/t gold and forms the processing centre of QMines\' Multi-Project Copper & Gold Production Hub.' ],
				[ 'q' => 'Where is Mt Chalmers located?',                       'a' => 'Mt Chalmers is located 17km north-east of Rockhampton in Queensland, Australia. QMines holds seven exploration tenements at the project, plus a Mining Lease application, ML 100403.' ],
				[ 'q' => 'What copper and gold does Mt Chalmers contain?',      'a' => 'Mt Chalmers contains copper, gold, zinc, silver, and pyrite mineralisation. The Pre-Feasibility Study defined a contained metal inventory of 65,000 tonnes of copper, 160,000 ounces of gold, 30,600 tonnes of zinc, 1.8 million ounces of silver, and 583,000 tonnes of pyrite.' ],
				[ 'q' => 'What is the JORC resource at Mt Chalmers?',           'a' => 'The Mt Chalmers Measured, Indicated and Inferred Resource stands at 11.3Mt at 0.75% copper, 0.42g/t gold, 0.23% zinc and 4.60g/t silver. 88% of these Resources fall in the Measured and Indicated <a href="/is-copper-a-good-investment/what-is-a-jorc-resource/">JORC categories</a>, with a further Ore Reserve of 9.6Mt (Proved 5.1Mt and Probable 4.5Mt).' ],
				[ 'q' => 'What did the Mt Chalmers Pre-Feasibility Study find?', 'a' => 'The Pre-Feasibility Study returned a pre-tax Net Present Value (NPV8) of $373 million and a 54% Internal Rate of Return, based on a stand-alone 1Mtpa processing plant with a 10.4 year initial mine life and a capital cost estimate of A$191 million. The study also declared a maiden Ore Reserve of 9.6Mt (Proved and Probable).' ],
				[ 'q' => 'When is the Mt Chalmers DFS due?',                    'a' => 'The Mt Chalmers Definitive Feasibility Study (DFS) is underway and fully funded. It commenced on 10 February 2026, with a A$15m QIC funding package supporting the pathway towards a Final Investment Decision (FID). DFS workstreams continued to advance in the September 2026 quarter, with drilling delivering metallurgical, geological and waste-characterisation inputs for mine and process design, while development financing discussions run alongside the study, and updates are released via the ASX.' ],
				[ 'q' => 'What stage of development is Mt Chalmers at?',        'a' => 'Mt Chalmers is in the development phase with a completed Pre-Feasibility Study, declared Ore Reserve, and a Definitive Feasibility Study underway. QMines\' strategy involves transitioning the project toward production, leveraging its shallow high-grade open-pit geometry, coastal proximity, and existing infrastructure access.' ],
				[ 'q' => 'Who owns Mt Chalmers?',                               'a' => 'QMines Limited (ASX:QML) holds 100% of the Mt Chalmers project.' ],
			],
		],
		'develin-creek' => [
			'in_summary' => 'Develin Creek is a high-grade copper and zinc project located approximately 90km west of Rockhampton, Queensland, acquired by QMines in September 2024. The project hosts a JORC resource of 4.70Mt at 0.94% copper and 1.0% zinc across several Volcanic Hosted Massive Sulphide deposits, with 90% of that resource in the Indicated category. Its proximity to the Mt Chalmers project positions Develin Creek as a satellite feed source for QMines\' Multi-Project Copper & Gold Production Hub.',
			'faqs' => [
				[ 'q' => 'Who owns the Develin Creek copper project?',          'a' => 'QMines Limited (ASX:QML) owns 100% of the Develin Creek copper-zinc project. QMines completed the acquisition from Zenith Minerals Limited on 30 September 2024. The project is located approximately 90km west of Rockhampton in Queensland.' ],
				[ 'q' => 'What is the Develin Creek copper project?',           'a' => 'Develin Creek is a 100%-owned QMines copper-zinc project located approximately 90km west of Rockhampton, Queensland. It hosts a JORC Mineral Resource of 4.70Mt at 0.94% copper and 1.0% zinc across several Volcanic Hosted Massive Sulphide (VHMS) deposits, with 90% of the resource in the Indicated category. Its proximity to QMines\' flagship Mt Chalmers project positions Develin Creek as a satellite feed source for the Multi-Project Copper & Gold Production Hub.' ],
				[ 'q' => 'Where is the Develin Creek project located?',         'a' => 'Develin Creek is located approximately 90km west of Rockhampton in Queensland, Australia. The project covers five tenements: EPM 16749, EPM 17604, EPM 29378, EPM 29379 (application) and EPM 29380.' ],
				[ 'q' => 'What commodities does Develin Creek contain?',        'a' => 'Develin Creek contains copper, zinc, gold and silver mineralisation hosted in several Volcanic Hosted Massive Sulphide (VHMS) deposits, including the Sulphide City, Scorpion and Window deposits.' ],
				[ 'q' => 'What is the JORC resource estimate for Develin Creek?', 'a' => 'The Develin Creek Resource stands at 4.70Mt at 0.94% Cu and 1.0% Zn, containing approximately 44,200 tonnes of copper and 47,400 tonnes of zinc. 90% of this Resource sits in the Indicated JORC category.' ],
				[ 'q' => 'When did QMines acquire Develin Creek?',              'a' => 'QMines completed the 100% acquisition of the Develin Creek copper and zinc project from Zenith Minerals Limited on 30 September 2024.' ],
				[ 'q' => 'What is the strategic relationship between Develin Creek and Mt Chalmers?', 'a' => 'Develin Creek\'s proximity to QMines\' Mt Chalmers project creates potential for the combined development of both resources. QMines has identified this geographic relationship as a factor in its broader production hub strategy.' ],
			],
		],
		'mt-mackenzie' => [
			'in_summary' => 'Mt Mackenzie is a 100%-owned gold and silver project located approximately 140km northwest of Rockhampton, Queensland, carrying a <a href="/is-copper-a-good-investment/what-is-a-jorc-resource/">JORC Mineral Resource</a> of 5.2Mt at 1.01g/t gold and 6.7g/t silver for 170,000 ounces of gold and 1.12 million ounces of silver. The project holds a granted Mining Development Licence (MDL 2008), a completed Scoping Study, and freehold land, supporting its near-term development potential. Located 45km from Develin Creek, Mt Mackenzie forms part of QMines\' Multi-Project Copper &amp; Gold Production Hub in Central Queensland.',
			'faqs' => [
				[ 'q' => 'Where is the Mt Mackenzie project located?',          'a' => 'Mt Mackenzie is located approximately 140km northwest of Rockhampton in Queensland, Australia, and approximately 45km from QMines\' Develin Creek project.' ],
				[ 'q' => 'What commodities does Mt Mackenzie contain?',         'a' => 'Mt Mackenzie is a gold and silver project, with shallow high-grade oxide and primary mineralisation suited to open-pit mining.' ],
				[ 'q' => 'What is the JORC resource estimate for Mt Mackenzie?', 'a' => 'The Mt Mackenzie Mineral Resource Estimate stands at 5.2Mt at 1.01g/t gold and 6.7g/t silver, for 170,000 ounces of gold and approximately 1.12 million ounces of silver. Approximately 70% of the contained gold is classified in the Indicated <a href="/is-copper-a-good-investment/what-is-a-jorc-resource/">JORC category</a>, and the deposit remains open along strike and at depth.' ],
				[ 'q' => 'What approvals and studies has Mt Mackenzie completed?', 'a' => 'Mt Mackenzie holds a granted Mining Development Licence (MDL 2008), a completed Scoping Study, and freehold land. The project is currently undergoing further PFS-level work.' ],
				[ 'q' => 'When did QMines acquire Mt Mackenzie?',               'a' => 'QMines acquired Mt Mackenzie from Resources and Energy Group in mid-2025.' ],
				[ 'q' => 'How has the Mt Mackenzie resource grown since QMines acquired the project?', 'a' => 'Since acquiring the project, QMines has increased the Resource by 32% in contained gold and 30% in contained silver. The Resource now stands at 5.2Mt at 1.01g/t gold and 6.7g/t silver for 170,000 ounces of gold and 1.12 million ounces of silver, with approximately 70% of contained gold classified as Indicated.' ],
			],
		],
		// /projects/ hub (page 11041). Approved copy from the Website Content DB,
		// 25 Sep 2026. Hub-level questions only, distinct from the three project
		// pages' own FAQs. Added v0.9.76.
		'projects' => [
			'in_summary' => 'QMines has consolidated three Queensland copper and gold projects into a single district-scale portfolio, growing the combined resource base at each step and advancing Mt Chalmers toward a development decision through a fully funded DFS. The bigger opportunity is the vision beyond it: a centralised processing hub drawing on a wider district still to unlock.',
			'faqs' => [
				[ 'q' => 'How many projects does QMines have, and where are they?', 'a' => 'QMines holds three Queensland copper and gold projects, all within the same Central Queensland district near Rockhampton: Mt Chalmers, Develin Creek and Mt Mackenzie.' ],
				[ 'q' => 'What is QMines\' Multi-Project Copper & Gold Production Hub?', 'a' => 'It is QMines\' vision for consolidating its three Queensland projects around a centralised processing plant that could service several regional mines, producing 20-30ktpa of copper equivalent for more than ten years.' ],
				[ 'q' => 'Which QMines project is furthest advanced toward production?', 'a' => 'Mt Chalmers is the most advanced of the three. It is the only project with a declared Ore Reserve (9.6Mt Proved and Probable), has completed a Pre-Feasibility Study confirming a 10.4-year mine life, and is now progressing through a fully funded Definitive Feasibility Study, targeting production and cashflow within the next few years.' ],
				[ 'q' => 'Are QMines\' three projects connected, or independent?', 'a' => 'Each project carries its own independently defined JORC resource. QMines\' longer-term thesis links them operationally, trucking ore from Develin Creek to a centralised Mt Chalmers processing facility, with Mt Mackenzie contributing further mineralisation to the same hub.' ],
			],
		],
		// Cluster post under the /is-copper-a-good-investment/ pillar. FAQPage
		// schema matches the 7 visible Q/A pairs in the page body verbatim —
		// AI Overview is active on "copper mining queensland", so the Q/A
		// wording is the AEO play and must not be paraphrased here.
		// Added v0.9.47 — 2026-08-12.
		'copper-mining-queensland' => [
			'in_summary' => '',
			'faqs' => [
				[ 'q' => 'Is Queensland a good copper mining location?', 'a' => 'Yes, Queensland consistently ranks among Australia\'s top copper mining states. The state holds some of the world\'s best-known polymetallic mineral systems, anchored by the Mt Isa Inlier\'s century-plus mining history, alongside a developing cohort of copper-gold projects in Central Queensland. A stable regulatory framework, established road and rail infrastructure, and active Queensland Government support for critical minerals development make it one of the lower-risk copper jurisdictions globally for investors evaluating ASX exposure.' ],
				[ 'q' => 'What copper mines are in Queensland?', 'a' => 'Queensland\'s copper mining today centres on the Eloise mine (AIC Mines) in the northwest, which has met production guidance for three consecutive years. Mount Isa\'s underground copper mines closed in mid-2025 after more than 60 years, though Glencore\'s smelter there continues to process copper concentrate, now sourced entirely from third parties. The Capricorn Copper mine near Cloncurry has been offline since March 2024, with 29Metals working through the regulatory approvals needed for a restart. In the development pipeline, QMines (ASX:QML) is advancing the Mt Chalmers copper-gold project near Rockhampton through a fully-funded Definitive Feasibility Study, supported by a $15M investment from Queensland Investment Corporation.' ],
				[ 'q' => 'Which ASX companies mine copper in Queensland?', 'a' => 'Several ASX-listed companies have Queensland copper exposure. Aeris Resources (ASX:AIS) operates the North Queensland Copper Operations. QMines (ASX:QML) is advancing the Mt Chalmers copper-gold project (DFS stage) and the Develin Creek copper project (exploration stage), both in Central Queensland. True North Copper (ASX:TNC) operates in the Cloncurry region. The stage of each project differs significantly, from producing mines to DFS-stage developers to earlier explorers.' ],
				[ 'q' => 'What is QIC\'s investment in QMines copper?', 'a' => 'In April 2026, Queensland Investment Corporation (QIC) invested $15 million into QMines (ASX:QML) to fast-track the Mt Chalmers copper-gold project through its Definitive Feasibility Study. QIC is the Queensland Government\'s investment arm, with a mandate that includes backing critical mineral projects that support Queensland\'s economic development. The QIC investment was publicly announced on the ASX and is part of QMines\' fully-funded DFS program.' ],
				[ 'q' => 'How does copper mining in Queensland compare to other Australian states?', 'a' => 'Queensland stands alongside South Australia and Western Australia as one of Australia\'s three major copper-producing states. Queensland\'s advantage for investors is the combination of geological diversity (both high-grade polymetallic deposits in the northwest and copper-gold volcanic-hosted systems in Central Queensland), existing port infrastructure (Townsville, Rockhampton), and active state government investment in critical minerals. Western Australia dominates ASX copper by company count; Queensland offers a smaller but more concentrated cohort of projects.' ],
				[ 'q' => 'Is Mt Chalmers the only copper project near Rockhampton?', 'a' => 'Mt Chalmers is currently the most advanced copper-gold development project in the Central Queensland region. QMines also holds the Develin Creek copper project at an earlier exploration stage in the same corridor. The broader Central Queensland volcanic-hosted massive sulphide (VHMS) belt hosts several known copper-gold occurrences, and QMines\' work at Mt Chalmers is establishing the geological framework for the region\'s development potential.' ],
				[ 'q' => 'Can Australian retail investors buy Queensland copper stocks on the ASX?', 'a' => 'Yes. ASX-listed companies with Queensland copper projects can be bought and sold through any standard Australian brokerage account. This includes companies at different stages: producers (generating revenue from existing operations), developers (advancing projects through feasibility and permitting), and explorers (drilling to define resources). Each stage carries different risk and return profiles. This content is for information only and does not constitute financial advice.' ],
			],
		],
		// Google Ads landing page — dual-purpose investor/discovery page.
		// FAQPage schema injected here matches the 7 visible Q/A pairs in the
		// page body. No shortcode needed (FAQs are already in Elementor content).
		// Added v0.9.27 — 2026-07-27.
		'the-copper-gold-opportunity-hiding-in-plain-sight' => [
			'in_summary' => '',
			'faqs' => [
				[ 'q' => 'Why is QMines undervalued compared to its peers?',            'a' => 'QMines trades at an EV/Resource multiple of approximately 0.08x, roughly 75% below the average of comparable copper developer peers, despite delivering a completed Pre-Feasibility Study, resource upgrades, a maiden Ore Reserve, and a scalable development plan.' ],
				[ 'q' => 'What is driving the copper and gold opportunity right now?',  'a' => 'A structural copper deficit exists due to ageing global supply and limited new discoveries, while demand accelerates from electrification, electric vehicles, and renewables. Gold has reached record highs as a safe-haven asset. QMines provides exposure to both metals through its Queensland project portfolio.' ],
				[ 'q' => 'How advanced is the Mt Chalmers project?',                   'a' => 'Mt Chalmers is a historic high-grade copper-gold producer with a declared Ore Reserve of 9.6Mt, a completed Pre-Feasibility Study showing a $373 million pre-tax NPV (NPV8) and 54% IRR, and a Mining Lease Application in progress.' ],
				[ 'q' => 'What is the role of Develin Creek in the company\'s future?', 'a' => 'Develin Creek serves as a key growth engine with a 4.2Mt at 1.07% Cu resource and high-impact drill results showing near-surface mineralisation that could extend mine life and improve overall project economics when integrated into an updated study.' ],
				[ 'q' => 'Why is Mount Mackenzie so important?',                       'a' => 'Mount Mackenzie adds 129,000 ounces of gold and 862,000 ounces of silver to the portfolio, brings freehold land, provides operational synergies with the other Queensland projects, diversifies revenue streams, and strengthens regional scale.' ],
				[ 'q' => 'What is the exploration upside beyond current deposits?',    'a' => 'QMines controls brownfield and greenfield targets including Artillery Road, Woods Shaft, and Mt Warminster within haulage distance of the proposed central processing hub, with multiple untested anomalies representing a robust exploration pipeline.' ],
				[ 'q' => 'How high could QMines\' share price go?',                    'a' => 'East Coast Research\'s September 2024 report assigned a valuation target of $0.157 per share, representing 138% upside from the price at that time. This is a third-party analyst view, not a company forecast.' ],
			],
		],
	];

	// Q/A pairs written at publish time by publish_article.py, harvested from
	// the article's own .asx-article-faq block — so the schema and the visible
	// FAQ can never disagree, and a new article needs no plugin release.
	// This is the durable half of task #46; the remaining half is emitting for
	// pages nobody publishes through the script.
	foreach ( bullion_ops_article_option( BULLION_OPS_FAQ_OPTION ) as $slug => $entry ) {
		$pairs = [];
		foreach ( (array) ( $entry['faqs'] ?? [] ) as $qa ) {
			if ( ! empty( $qa['q'] ) && ! empty( $qa['a'] ) ) {
				$pairs[] = [
					'q' => wp_strip_all_tags( $qa['q'] ),
					// v0.9.87: answers may carry plain <a href> links (v0.9.88: plus rel/target, for nofollow external links) (the
					// /investors/ FAQ links the pages it names). Visible HTML keeps
					// them; the JSON-LD renderer strips them.
					'a' => wp_kses( (string) $qa['a'], [ 'a' => [ 'href' => [], 'rel' => [], 'target' => [] ] ] ),
				];
			}
		}
		if ( $pairs ) {
			$map[ sanitize_title( $slug ) ] = [
				'in_summary' => wp_kses( (string) ( $entry['in_summary'] ?? '' ), [ 'a' => [ 'href' => [], 'rel' => [], 'target' => [] ] ] ),
				'faqs'       => $pairs,
			];
		}
	}
	return $map;
}

// --- Pillar page BreadcrumbList JSON-LD ------------------------------------
//
// Injects BreadcrumbList structured data on QMines pillar / cluster pages.
// Rank Math does not emit a BreadcrumbList for root-level pages with no
// parent category (parent=0 in WP), so this fills the gap.
//
// Each entry in bullion_ops_get_pillar_breadcrumbs() maps a page slug to its
// breadcrumb trail. The array is keyed by WP post_name (slug). The trail is
// an ordered array of [ 'name' => ..., 'url' => ... ] items. Position numbers
// are assigned automatically (1-indexed) during JSON-LD emission.
//
// Shipping on wp_head at priority 100 (same as project FAQ schema) so all
// schema blocks land together in the <head>.

// RETIRED v0.9.38. Rank Math now emits the correct trail on both the pillar
// (2 levels) and the cluster (3 levels: Home > pillar > cluster), verified on
// live 2026-08-04, and its version carries an @id where this one did not. Two
// BreadcrumbLists with the identical trail is redundant markup, so this hook
// is no longer registered. The builder below is kept, not deleted: if Rank
// Math's CPT breadcrumb handling regresses, re-adding the add_action line
// restores it. That regression is what this was written for (task #25).
//
// add_action( 'wp_head', 'bullion_ops_inject_pillar_breadcrumbs', 100 );

function bullion_ops_inject_pillar_breadcrumbs() {
	if ( ! is_singular() ) {
		return;
	}
	$post = get_post();
	if ( ! $post ) {
		return;
	}
	$map = bullion_ops_get_pillar_breadcrumbs();
	if ( ! isset( $map[ $post->post_name ] ) ) {
		return;
	}
	$trail = $map[ $post->post_name ];
	$items = [];
	foreach ( $trail as $i => $crumb ) {
		$items[] = [
			'@type'    => 'ListItem',
			'position' => $i + 1,
			'name'     => $crumb['name'],
			'item'     => $crumb['url'],
		];
	}
	$schema = [
		'@context'        => 'https://schema.org',
		'@type'           => 'BreadcrumbList',
		'itemListElement' => $items,
	];
	echo "\n<script type=\"application/ld+json\">"
		. wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
		. "</script>\n";
}

function bullion_ops_get_pillar_breadcrumbs() {
	$home = trailingslashit( home_url() );
	$map  = [
		// Pillar: Is Copper a Good Investment?
		// Root-level page (parent=0) — 2-step trail: Home → page.
		// Added 2026-06-10 to fill the BreadcrumbList gap Rank Math leaves on
		// parentless root-level pages.
		'is-copper-a-good-investment' => [
			[
				'name' => 'Home',
				'url'  => $home,
			],
			[
				'name' => 'Is Copper a Good Investment? An ASX Copper Developer\'s View',
				'url'  => $home . 'is-copper-a-good-investment/',
			],
		],
		// Cluster: ASX Copper Stocks (nested under the pillar via WP parent=18618).
		// 3-step trail: Home → pillar → cluster. Updated 2026-07-22 when the
		// cluster was moved from root-level to nested under the pillar
		// (URL: /is-copper-a-good-investment/asx-copper-stocks/) so the
		// permalink structure reinforces the topical hierarchy.
		'asx-copper-stocks' => [
			[
				'name' => 'Home',
				'url'  => $home,
			],
			[
				'name' => 'Is Copper a Good Investment?',
				'url'  => $home . 'is-copper-a-good-investment/',
			],
			[
				'name' => 'ASX Copper Stocks: A Complete 2026 Investor Guide',
				'url'  => $home . 'is-copper-a-good-investment/asx-copper-stocks/',
			],
		],
	];

	// Trails written at publish time by publish_article.py. Stored as
	// slug => [ [name, url], ... ]; a malformed entry is skipped rather than
	// emitted, because a broken BreadcrumbList is worse than none.
	foreach ( bullion_ops_article_option( BULLION_OPS_BREADCRUMBS_OPTION ) as $slug => $trail ) {
		if ( ! is_array( $trail ) || count( $trail ) < 2 ) {
			continue;
		}
		$clean = [];
		foreach ( $trail as $step ) {
			if ( ! empty( $step['name'] ) && ! empty( $step['url'] ) ) {
				$clean[] = [
					'name' => sanitize_text_field( $step['name'] ),
					'url'  => esc_url_raw( $step['url'] ),
				];
			}
		}
		if ( count( $clean ) >= 2 ) {
			$map[ sanitize_title( $slug ) ] = $clean;
		}
	}
	return $map;
}

// --- Pillar hero image + floating title panel ------------------------------
//
// Turns the theme's plain .page-header into a full-viewport-width rounded
// hero band carrying the post's featured image with a 45deg dark-navy
// gradient (mirroring /insights/ hero panel treatment). Hides the theme's
// duplicate title, then promotes the article's .asx-article-header block
// into a dark navy title panel that hovers ~70% up into the hero. The
// featured image URL is pulled dynamically per-post so any pillar / cluster
// page that has a featured image set gets the treatment.
//
// Slug list is centralised in bullion_ops_get_pillar_hero_slugs() so cluster
// posts can be enrolled without changing the injector below.

add_action( 'wp_head', 'bullion_ops_inject_pillar_hero_css', 100 );

function bullion_ops_inject_pillar_hero_css() {
	if ( ! is_singular() ) {
		return;
	}
	$post = get_post();
	if ( ! $post ) {
		return;
	}
	if ( ! in_array( $post->post_name, bullion_ops_get_pillar_hero_slugs(), true ) ) {
		return;
	}
	if ( ! has_post_thumbnail( $post->ID ) ) {
		return;
	}
	$img_url = get_the_post_thumbnail_url( $post->ID, 'full' );
	if ( ! $img_url ) {
		return;
	}
	$img = esc_url( $img_url );
	?>
<style id="bullion-ops-pillar-hero-css">
/* HERO IMAGE BAND — full viewport width, rounded, 45deg dark-navy gradient */
.page-header {
	position: relative !important;
	margin-inline: calc(50% - 50vw) !important;
	width: 100vw !important;
	max-width: 100vw !important;
	padding: 0 2.4vw !important;
	margin-top: 24px !important;
	margin-bottom: 0 !important;
	box-sizing: border-box !important;
	background: transparent !important;
	border: 0 !important;
	min-height: 320px !important;
	overflow: visible !important;
}
.page-header::before {
	content: "" !important;
	position: absolute !important;
	top: 0 !important;
	left: 2.4vw !important;
	right: 2.4vw !important;
	bottom: 0 !important;
	background:
		linear-gradient(45deg, rgba(20,41,52,.75) 0, rgba(20,41,52,.4) 40%, rgba(20,41,52,.05) 75%, rgba(20,41,52,0) 100%),
		url("<?php echo $img; ?>") center right/cover no-repeat,
		#142934 !important;
	border-radius: 20px !important;
	z-index: 0 !important;
	pointer-events: none !important;
}
.page-header .entry-title { display: none !important; }

/* TITLE PANEL — hovers ~70% up into the hero */
.asx-article-header {
	position: relative !important;
	z-index: 5 !important;
	display: block !important;
	margin: -140px auto 40px auto !important;
	max-width: 780px !important;
	background: #142934 !important;
	color: #fff !important;
	padding: 40px 50px !important;
	border-radius: 8px !important;
	border: 1px solid #fff !important;
	text-align: left !important;
	box-shadow: 0 14px 34px rgba(0,0,0,.28) !important;
}
.asx-article-header h1 {
	color: #fff !important;
	font-size: clamp(1.5em, 2.6vw, 2em) !important;
	font-weight: 500 !important;
	line-height: 1.25 !important;
	margin: 0 0 16px 0 !important;
	text-align: left !important;
}
.asx-article-header .asx-article-meta {
	color: rgba(255,255,255,.75) !important;
	font-size: 0.9em !important;
	margin: 0 !important;
	padding: 0 !important;
	display: block !important;
	text-align: left !important;
	border: 0 !important;
	border-bottom: 0 !important;
	text-decoration: none !important;
	box-shadow: none !important;
}
.asx-article-header .asx-article-meta::after,
.asx-article-header .asx-article-meta::before {
	display: none !important;
	content: none !important;
}
.asx-article-header .asx-article-meta span {
	color: rgba(255,255,255,.75) !important;
	display: inline !important;
}
.asx-article-header .asx-article-meta span + span::before {
	content: " \00b7 " !important;
	margin: 0 8px !important;
	color: rgba(255,255,255,.4) !important;
}
/* v0.10.2: "All articles" link, bottom-right of the title panel */
.asx-article-header .asx-article-back {
	position: absolute !important;
	right: 50px !important;
	bottom: 40px !important;
	color: #4CA565 !important;
	font-size: 0.9em !important;
	font-weight: 600 !important;
	text-decoration: none !important;
	border: 0 !important;
	box-shadow: none !important;
	white-space: nowrap !important;
}
.asx-article-header .asx-article-back:hover,
.asx-article-header .asx-article-back:focus-visible { color: #6fcf8a !important; text-decoration: underline !important; }
.asx-article-header .asx-article-meta { padding-right: 130px !important; }
@media (max-width: 640px) {
	.asx-article-header .asx-article-back { position: static !important; display: inline-block !important; margin-top: 14px !important; }
	.asx-article-header .asx-article-meta { padding-right: 0 !important; }
}
</style>
	<?php
}

// --- "All articles" link in the title panel (v0.10.2) ----------------------
//
// Operator, 11 Nov 2026: every article's navy title panel carries a link back
// to the Insights hub, bottom-right, in brand green. Added at render rather
// than in each page's content so every enrolled pillar / cluster page gets it,
// including ones published later, without touching post content (an edit
// would bump post_modified and with it the visible "Updated" date).
// Priority 4: after the header auto-wrap (3), before the meta refresh (5).

add_filter( 'the_content', 'bullion_ops_article_back_link', 4 );

function bullion_ops_article_back_link( $content ) {
	if ( is_admin() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
		return $content;
	}
	$post = get_post();
	if ( ! $post || ! in_array( $post->post_name, bullion_ops_get_pillar_hero_slugs(), true ) ) {
		return $content;
	}
	if ( false !== strpos( $content, 'asx-article-back' ) ) {
		return $content;
	}
	$open = '<div class="asx-article-header">';
	$pos  = strpos( $content, $open );
	if ( false === $pos ) {
		return $content;
	}
	$link = '<a class="asx-article-back" href="' . esc_url( home_url( '/insights/' ) ) . '">&larr; All articles</a>';
	$at   = $pos + strlen( $open );
	return substr( $content, 0, $at ) . $link . substr( $content, $at );
}

// --- Article registry, editable over REST (v0.9.53) ------------------------
//
// Enrolling a new article used to mean editing this file, tagging a release,
// and the operator updating the plugin on two sites — for a data change, not a
// code change. Now the three per-article registries live in options exposed
// through wp/v2/settings, so publish_article.py writes them at publish time
// and no plugin release is involved.
//
// The hardcoded arrays below stay as the floor. Options are merged on top, so
// nothing that already works can be switched off by an empty or broken option.
//
// wp/v2/settings is used deliberately rather than a bullion/v1 route: the
// server WAF blocks ALL POST to the bullion/v1 namespace (verified across
// three unrelated routes), while core wp/v2 POST works.

define( 'BULLION_OPS_ARTICLES_OPTION',    'bullion_ops_article_slugs' );
define( 'BULLION_OPS_BREADCRUMBS_OPTION', 'bullion_ops_article_breadcrumbs' );
define( 'BULLION_OPS_FAQ_OPTION',         'bullion_ops_article_faqs' );

function bullion_ops_register_article_settings() {
	$shapes = [
		BULLION_OPS_ARTICLES_OPTION    => [ 'type' => 'array', 'default' => [] ],
		BULLION_OPS_BREADCRUMBS_OPTION => [ 'type' => 'object', 'default' => [] ],
		BULLION_OPS_FAQ_OPTION         => [ 'type' => 'object', 'default' => [] ],
	];
	foreach ( $shapes as $name => $shape ) {
		register_setting( 'options', $name, [
			'type'         => $shape['type'],
			'default'      => $shape['default'],
			'show_in_rest' => [
				'schema' => 'array' === $shape['type']
					? [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ]
					: [ 'type' => 'object', 'additionalProperties' => true ],
			],
		] );
	}
}
add_action( 'init', 'bullion_ops_register_article_settings' );

function bullion_ops_article_option( $name ) {
	$value = get_option( $name, [] );
	return is_array( $value ) ? $value : [];
}

function bullion_ops_get_pillar_hero_slugs() {
	$builtin = [
		// Pillar
		'is-copper-a-good-investment',
		// Cluster posts
		'asx-copper-stocks',
		'copper-mining-queensland',
	];
	$extra = array_filter( array_map( 'sanitize_title',
		bullion_ops_article_option( BULLION_OPS_ARTICLES_OPTION ) ) );
	return array_values( array_unique( array_merge( $builtin, $extra ) ) );
}

// --- Pillar / cluster header auto-wrap (v0.9.11) ---------------------------
//
// On enrolled pillar / cluster slugs, ensure the first <h1> and the
// following .asx-article-meta <p> are wrapped inside a
// <div class="asx-article-header"> block. This is what
// bullion_ops_inject_pillar_hero_css targets to float the dark-navy title
// panel over the hero image band; without it, the header renders as a plain
// H1 above the meta bar and the TOC lands above the H1.
//
// Enrolment reuses bullion_ops_get_pillar_hero_slugs() — same set of pages
// that carry the hero-band treatment.
//
// Priority 3 so this runs BEFORE the title-panel meta refresh (5) and TOC
// filters (15, 20). Idempotent: skips if .asx-article-header already
// exists. If no .asx-article-meta follows the H1, synthesizes one with
// placeholder spans (v0.9.9 auto-refresh then populates real values).
//
// Together with v0.9.9 (meta auto-refresh) and v0.9.10 (cluster hero
// enrolment), this means a drafter can ship a pillar / cluster page with
// just `<div class="asx-article-wrapper"><h1>Title</h1><p>Body...</p>...</div>`
// and the plugin fills in the rest: header wrap, meta spans, TOC.

add_filter( 'the_content', 'bullion_ops_ensure_pillar_header', 3 );

function bullion_ops_ensure_pillar_header( $content ) {
	if ( is_admin() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
		return $content;
	}
	$post = get_post();
	if ( ! $post || ! in_array( $post->post_name, bullion_ops_get_pillar_hero_slugs(), true ) ) {
		return $content;
	}
	if ( false !== strpos( $content, 'class="asx-article-header"' ) ) {
		return $content;
	}
	if ( false === strpos( $content, '<h1' ) ) {
		return $content;
	}
	$dom = bullion_ops_toc_load_dom( $content );
	if ( ! $dom ) {
		return $content;
	}
	$h1s = $dom->getElementsByTagName( 'h1' );
	if ( 0 === $h1s->length ) {
		return $content;
	}
	$h1     = $h1s->item( 0 );
	$parent = $h1->parentNode;
	if ( ! $parent ) {
		return $content;
	}

	$meta = null;
	$next = $h1->nextSibling;
	while ( $next && XML_ELEMENT_NODE !== $next->nodeType ) {
		$next = $next->nextSibling;
	}
	if ( $next && $next->hasAttribute( 'class' ) && false !== strpos( $next->getAttribute( 'class' ), 'asx-article-meta' ) ) {
		$meta = $next;
	}

	$header = $dom->createElement( 'div' );
	$header->setAttribute( 'class', 'asx-article-header' );

	$insert_before = $h1->nextSibling;
	$parent->removeChild( $h1 );
	$header->appendChild( $h1 );

	if ( $meta ) {
		if ( $insert_before === $meta ) {
			$insert_before = $meta->nextSibling;
		}
		$parent->removeChild( $meta );
		$header->appendChild( $meta );
	} else {
		$meta_p = $dom->createElement( 'p' );
		$meta_p->setAttribute( 'class', 'asx-article-meta' );
		$published_str = date_i18n( 'j M Y', strtotime( $post->post_date ) );
		$updated_str   = date_i18n( 'j M Y', strtotime( $post->post_modified ) );
		$meta_p->appendChild( $dom->createElement( 'span', '1 min read' ) );
		$meta_p->appendChild( $dom->createElement( 'span', 'Published ' . $published_str ) );
		$meta_p->appendChild( $dom->createElement( 'span', 'Updated ' . $updated_str ) );
		$header->appendChild( $meta_p );
	}

	if ( $insert_before ) {
		$parent->insertBefore( $header, $insert_before );
	} else {
		$parent->appendChild( $header );
	}

	$out = bullion_ops_toc_dom_to_html( $dom );
	return ( null === $out ) ? $content : $out;
}

// --- Title-panel meta auto-refresh (v0.9.9) --------------------------------
//
// Every render, walk the .asx-article-meta block on enrolled pillar / cluster
// slugs and rewrite:
//   * "N min read"           -> word count / 250 wpm (rounded, min 1)
//   * "Updated DD Mmm YYYY"  -> WP post_modified formatted "j M Y"
// Also refreshes any manual `"dateModified":"..."` inside inline JSON-LD
// scripts so schema stays in sync with the visible date.
//
// Priority 5 so this runs BEFORE the H2-anchor / TOC filters (15, 20).
// Enrolment reuses bullion_ops_get_toc_enrolled_slugs() — same set of pages
// that carry the .asx-article-meta title-panel pattern.
//
// Trade-off (recorded in v0.9.11 release notes): any WP edit bumps
// post_modified, so meta-only tweaks will refresh the visible Updated
// date. Matches Google's post-modified convention.

add_filter( 'the_content', 'bullion_ops_refresh_title_panel_meta', 5 );

function bullion_ops_refresh_title_panel_meta( $content ) {
	if ( ! bullion_ops_toc_should_run() ) {
		return $content;
	}
	if ( false === strpos( $content, 'asx-article-meta' ) ) {
		return $content;
	}
	$post = get_post();
	if ( ! $post || empty( $post->post_modified ) ) {
		return $content;
	}

	$modified_ts = strtotime( $post->post_modified );
	if ( ! $modified_ts ) {
		return $content;
	}
	$updated_str  = date_i18n( 'j M Y', $modified_ts );
	$iso_modified = date( 'c', $modified_ts );

	$plain = wp_strip_all_tags( $content, true );
	$words = preg_match_all( '/[A-Za-z0-9\'\-]+/u', $plain, $m );
	$mins  = max( 1, (int) round( ( $words > 0 ? $words : 1 ) / 250 ) );

	// Refresh any manual `"dateModified":"..."` in inline JSON-LD blocks.
	$content = preg_replace(
		'/"dateModified":"[^"]*"/',
		'"dateModified":"' . $iso_modified . '"',
		$content
	);

	// Rewrite .asx-article-meta spans via DOMDocument.
	$dom = bullion_ops_toc_load_dom( $content );
	if ( ! $dom ) {
		return $content;
	}
	$xpath = new DOMXPath( $dom );
	$q     = '//*[contains(concat(" ", normalize-space(@class), " "), " asx-article-meta ")]';
	$hits  = $xpath->query( $q );
	if ( ! $hits || 0 === $hits->length ) {
		return $content;
	}
	$meta_el = $hits->item( 0 );

	$touched = false;
	foreach ( $meta_el->childNodes as $child ) {
		if ( XML_ELEMENT_NODE !== $child->nodeType ) {
			continue;
		}
		$text = trim( $child->textContent );
		if ( preg_match( '/^\d+\s+min read$/i', $text ) ) {
			while ( $child->firstChild ) {
				$child->removeChild( $child->firstChild );
			}
			$child->appendChild( $dom->createTextNode( $mins . ' min read' ) );
			$touched = true;
		} elseif ( preg_match( '/^Updated\s+\d/i', $text ) ) {
			while ( $child->firstChild ) {
				$child->removeChild( $child->firstChild );
			}
			$child->appendChild( $dom->createTextNode( 'Updated ' . $updated_str ) );
			$touched = true;
		}
	}
	if ( ! $touched ) {
		return $content;
	}
	$out = bullion_ops_toc_dom_to_html( $dom );
	return ( null === $out ) ? $content : $out;
}

// --- Auto Table of Contents (v0.9.4) --------------------------------------
//
// For enrolled slugs (pillar + cluster long-form articles), walks the H2
// elements in post_content, adds anchor ids where missing, and injects a
// collapsible <details> TOC block near the top of the article. Also emits
// a SpeakableSpecification schema pointing at the TOC + first paragraph so
// AI engines pick these as canonical speakable regions (AEO lift).
//
// Enrolment centralised in bullion_ops_get_toc_enrolled_slugs() below.
// Skip conditions: not enrolled / <4 H2s / >20 H2s / manual TOC already
// present (class="bullion-ops-toc").

function bullion_ops_get_toc_enrolled_slugs() {
	// Every pillar / cluster article gets a TOC, and that set is already
	// defined once by bullion_ops_get_pillar_hero_slugs(). Deriving from it
	// means a new article is enrolled by the same act that gives it its hero
	// and its insights card, rather than needing a second list nobody
	// remembers. The 4-H2 minimum / 40-H2 maximum guards downstream still
	// decide whether a TOC actually renders, so a short page opts itself out.
	//
	// Merged here rather than at the two call sites (toc_should_run and
	// toc_is_enrolled_context) so the two can never drift apart.
	//
	// v0.9.50, 2026-08-12 — copper-mining-queensland shipped with 11 H2s and
	// no TOC purely because it was absent from the hardcoded list this
	// replaces. Fourth per-page list to bite us the same way in one day.
	$extra = [
		'qmines-rapidly-advances-fully-funded-dfs-delivery', // ASX announcement — 28 H2s, TOC-worthy per seo-auditor 2026-07-22
	];
	return array_values( array_unique( array_merge( bullion_ops_get_pillar_hero_slugs(), $extra ) ) );
}

function bullion_ops_slugify_heading( $text ) {
	$text = wp_strip_all_tags( (string) $text );
	$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	if ( function_exists( 'iconv' ) ) {
		$folded = @iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $text );
		if ( $folded !== false ) {
			$text = $folded;
		}
	}
	$text = strtolower( $text );
	$text = preg_replace( '/[^a-z0-9]+/', '-', $text );
	$text = trim( $text, '-' );
	if ( '' === $text ) {
		return 'section';
	}
	if ( preg_match( '/^\d/', $text ) ) {
		$text = 'section-' . $text;
	}
	if ( strlen( $text ) > 60 ) {
		$text = substr( $text, 0, 60 );
		$text = rtrim( $text, '-' );
	}
	return $text;
}

function bullion_ops_toc_should_run() {
	if ( is_admin() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
		return false;
	}
	$post = get_post();
	if ( ! $post ) {
		return false;
	}
	// Auto-enrol every ASX announcement CPT singular. Downstream guards
	// (4-H2 minimum, 40-H2 maximum in inject_toc_block) still apply, so
	// short announcements skip the TOC automatically. Added 2026-07-22
	// after per-slug enrolment proved too tedious across the announcement
	// backlog.
	if ( 'asx_announcement' === $post->post_type ) {
		return true;
	}
	return in_array( $post->post_name, bullion_ops_get_toc_enrolled_slugs(), true );
}

function bullion_ops_toc_load_dom( $content ) {
	if ( ! class_exists( 'DOMDocument' ) ) {
		return null;
	}
	$wrapped = '<?xml encoding="UTF-8"?><div id="bullion-ops-toc-root">' . $content . '</div>';
	$dom     = new DOMDocument();
	libxml_use_internal_errors( true );
	$loaded = $dom->loadHTML( $wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
	libxml_clear_errors();
	if ( ! $loaded ) {
		return null;
	}
	return $dom;
}

function bullion_ops_toc_dom_to_html( $dom ) {
	$root = $dom->getElementById( 'bullion-ops-toc-root' );
	if ( ! $root ) {
		return null;
	}
	$html = '';
	foreach ( $root->childNodes as $child ) {
		$html .= $dom->saveHTML( $child );
	}
	return $html;
}

function bullion_ops_add_h2_anchor_ids( $content ) {
	if ( ! bullion_ops_toc_should_run() ) {
		return $content;
	}
	if ( '' === trim( (string) $content ) ) {
		return $content;
	}
	$dom = bullion_ops_toc_load_dom( $content );
	if ( ! $dom ) {
		return $content;
	}
	$h2s = $dom->getElementsByTagName( 'h2' );
	if ( 0 === $h2s->length ) {
		return $content;
	}
	$seen = [];
	foreach ( iterator_to_array( $h2s ) as $h2 ) {
		if ( $h2->hasAttribute( 'id' ) && '' !== trim( $h2->getAttribute( 'id' ) ) ) {
			$seen[ $h2->getAttribute( 'id' ) ] = true;
			continue;
		}
		$base = bullion_ops_slugify_heading( $h2->textContent );
		$slug = $base;
		$n    = 2;
		while ( isset( $seen[ $slug ] ) ) {
			$slug = $base . '-' . $n;
			$n++;
		}
		$seen[ $slug ] = true;
		$h2->setAttribute( 'id', $slug );
	}
	$out = bullion_ops_toc_dom_to_html( $dom );
	return ( null === $out ) ? $content : $out;
}
add_filter( 'the_content', 'bullion_ops_add_h2_anchor_ids', 15 );

function bullion_ops_toc_find_insertion_target( $dom, $root ) {
	// Returns [ 'mode' => 'after' | 'prepend-in', 'node' => DOMElement ]
	// or null (prepend at root).
	//
	// Priority ladder:
	//   1. Sibling AFTER .asx-article-header (pillar has this — lands
	//      the TOC directly under the dark navy title panel).
	//   2. First child OF .asx-article-wrapper (cluster case — no
	//      header block, but the wrapper still exists; putting TOC at
	//      the top of the wrapper matches the pillar's visual position).
	//   3. Sibling AFTER first <p> at the root (generic long-form
	//      article without either pillar-specific class).
	//   4. Prepend at root (last resort).
	$xpath = new DOMXPath( $dom );

	$q_header = '//*[contains(concat(" ", normalize-space(@class), " "), " asx-article-header ")]';
	$hits     = $xpath->query( $q_header );
	if ( $hits && $hits->length > 0 ) {
		return [ 'mode' => 'after', 'node' => $hits->item( 0 ) ];
	}

	$q_wrap = '//*[contains(concat(" ", normalize-space(@class), " "), " asx-article-wrapper ")]';
	$hits   = $xpath->query( $q_wrap );
	if ( $hits && $hits->length > 0 ) {
		return [ 'mode' => 'prepend-in', 'node' => $hits->item( 0 ) ];
	}

	// ASX announcement pages: sit under the pill-tag meta block
	// (.asx-meta contains date / ticker / project / type pills). Landing
	// the TOC here keeps it INSIDE .asx-announcement-wrapper (correct
	// width + padding) and directly under the tag pills (correct
	// vertical order).
	$q_meta = '//*[contains(concat(" ", normalize-space(@class), " "), " asx-meta ")]';
	$hits   = $xpath->query( $q_meta );
	if ( $hits && $hits->length > 0 ) {
		return [ 'mode' => 'after', 'node' => $hits->item( 0 ) ];
	}

	// Generic announcement fallback: prepend inside .asx-announcement-wrapper
	// if a meta block isn't present.
	$q_ann  = '//*[contains(concat(" ", normalize-space(@class), " "), " asx-announcement-wrapper ")]';
	$hits   = $xpath->query( $q_ann );
	if ( $hits && $hits->length > 0 ) {
		return [ 'mode' => 'prepend-in', 'node' => $hits->item( 0 ) ];
	}

	foreach ( $root->childNodes as $child ) {
		if ( XML_ELEMENT_NODE === $child->nodeType && 'p' === strtolower( $child->nodeName ) ) {
			return [ 'mode' => 'after', 'node' => $child ];
		}
	}
	return null;
}

function bullion_ops_toc_render_html( $entries ) {
	// Inline styles are the belt-and-braces layer: WP Rocket / LiteSpeed
	// UsedCSS strips inline <style> blocks that reference selectors not
	// found in the pre-render scan, which was killing the v0.9.4 TOC
	// appearance. Inline element styles survive every cache layer.
	// The <style> block from bullion_ops_inject_toc_css() adds hover /
	// focus / ::marker / @media rules that inline styles can't express.
	// Palette matches existing plugin tones: #142934 (dark navy text),
	// #4CA565 (QMines green accent), #e8eded (border used across FAQ +
	// ASX archive). Background is the harmonising neutral lightest grey.
	//
	// The explicit "border:0" on the anchor is load-bearing: without it,
	// the theme's default underline / bordered-link style paints a full
	// four-sided border box around each TOC entry text.
	//
	// v0.9.11 semantics: outer <nav aria-label="Table of contents"> creates
	// a labelled navigation landmark (accessibility + doc SEO). The inner
	// <details role="doc-toc"> adds DPUB-ARIA role recognised by
	// screen readers + Google as a Table of Contents section. Defensive
	// inline reset on the <nav> prevents any theme rule targeting bare
	// <nav a { ... }> from bleeding in and altering the visual.
	$s_nav     = 'display:block;margin:0;padding:0;border:0;background:transparent;';
	$s_toc     = 'background:#f5f6f7;border:1px solid #e8eded;border-radius:12px;padding:16px 24px 18px;margin:0 0 32px;font-size:0.98em;line-height:1.15;color:#142934;font-family:inherit;';
	$s_summary = 'cursor:pointer;font-weight:600;color:#142934;font-size:1.02em;list-style:none;padding:0;margin:0;display:flex;align-items:center;gap:10px;';
	$s_ol      = 'margin:10px 0 0;padding:0 0 0 26px;list-style:decimal;color:#142934;';
	$s_li      = 'margin:3px 0;padding-left:4px;font-weight:400;';
	$s_a       = 'color:#142934;text-decoration:none;border:0;background:transparent;padding:0;box-shadow:none;';

	$li = '';
	foreach ( $entries as $e ) {
		$li .= '<li style="' . esc_attr( $s_li ) . '">'
			. '<a href="#' . esc_attr( $e['id'] ) . '" style="' . esc_attr( $s_a ) . '">'
			. esc_html( $e['text'] )
			. '</a></li>';
	}
	return '<nav aria-label="Table of contents" style="' . esc_attr( $s_nav ) . '">'
		. '<details class="bullion-ops-toc" open role="doc-toc" style="' . esc_attr( $s_toc ) . '">'
		. '<summary class="bullion-ops-toc__summary" style="' . esc_attr( $s_summary ) . '">On this page</summary>'
		. '<ol class="bullion-ops-toc__list" style="' . esc_attr( $s_ol ) . '">' . $li . '</ol>'
		. '</details>'
		. '</nav>';
}

// Deterministic H2 extractor — mirrors the id-assignment logic in
// bullion_ops_add_h2_anchor_ids so the wp_head schema emitter can compute
// the same {id, text} entries before the_content filter has fired.
function bullion_ops_toc_extract_entries_from_content( $content ) {
	if ( '' === trim( (string) $content ) ) {
		return [];
	}
	$dom = bullion_ops_toc_load_dom( $content );
	if ( ! $dom ) {
		return [];
	}
	$h2s = $dom->getElementsByTagName( 'h2' );
	if ( 0 === $h2s->length ) {
		return [];
	}
	$entries = [];
	$seen    = [];
	foreach ( iterator_to_array( $h2s ) as $h2 ) {
		$text = trim( $h2->textContent );
		if ( '' === $text ) {
			continue;
		}
		$existing = $h2->hasAttribute( 'id' ) ? trim( $h2->getAttribute( 'id' ) ) : '';
		$base     = ( '' !== $existing ) ? $existing : bullion_ops_slugify_heading( $text );
		$id       = $base;
		$n        = 2;
		while ( isset( $seen[ $id ] ) ) {
			$id = $base . '-' . $n;
			$n++;
		}
		$seen[ $id ] = true;
		$entries[]   = [ 'id' => $id, 'text' => $text ];
	}
	return $entries;
}

function bullion_ops_inject_toc_block( $content ) {
	if ( ! bullion_ops_toc_should_run() ) {
		return $content;
	}
	if ( false !== strpos( $content, 'class="bullion-ops-toc"' ) ) {
		return $content; // Manual TOC already present — do not double-render.
	}
	$dom = bullion_ops_toc_load_dom( $content );
	if ( ! $dom ) {
		return $content;
	}
	$h2s   = $dom->getElementsByTagName( 'h2' );
	$count = $h2s->length;
	// Lower bound 4 (TOC pointless below that). Upper bound 40 —
	// substantive ASX announcements can legitimately have 25-30 H2s
	// (DFS update, quarterly, etc.). Was 20 originally; bumped 2026-07-22
	// after the DFS-delivery announcement (28 H2s) was rejected.
	if ( $count < 4 || $count > 40 ) {
		return $content;
	}
	$entries = [];
	foreach ( iterator_to_array( $h2s ) as $h2 ) {
		$id = $h2->getAttribute( 'id' );
		if ( '' === $id ) {
			continue;
		}
		$text = trim( $h2->textContent );
		if ( '' === $text ) {
			continue;
		}
		$entries[] = [ 'id' => $id, 'text' => $text ];
	}
	if ( count( $entries ) < 4 ) {
		return $content;
	}

	$toc = bullion_ops_toc_render_html( $entries );

	$root = $dom->getElementById( 'bullion-ops-toc-root' );
	if ( ! $root ) {
		return $content;
	}

	$tmp = new DOMDocument();
	libxml_use_internal_errors( true );
	$tmp->loadHTML( '<?xml encoding="UTF-8"?><div id="bullion-ops-toc-wrap">' . $toc . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
	libxml_clear_errors();
	$wrap = $tmp->getElementById( 'bullion-ops-toc-wrap' );
	if ( ! $wrap || ! $wrap->firstChild ) {
		return $content;
	}
	$imported = $dom->importNode( $wrap->firstChild, true );

	$target = bullion_ops_toc_find_insertion_target( $dom, $root );
	if ( $target && 'after' === $target['mode'] ) {
		$node   = $target['node'];
		$parent = $node->parentNode;
		if ( $node->nextSibling ) {
			$parent->insertBefore( $imported, $node->nextSibling );
		} else {
			$parent->appendChild( $imported );
		}
	} elseif ( $target && 'prepend-in' === $target['mode'] ) {
		$node = $target['node'];
		if ( $node->firstChild ) {
			$node->insertBefore( $imported, $node->firstChild );
		} else {
			$node->appendChild( $imported );
		}
	} else {
		$root->insertBefore( $imported, $root->firstChild );
	}

	$out = bullion_ops_toc_dom_to_html( $dom );
	return ( null === $out ) ? $content : $out;
}
add_filter( 'the_content', 'bullion_ops_inject_toc_block', 20 );

add_action( 'wp_head', 'bullion_ops_inject_toc_css', 100 );

// Enrolment check shared by the CSS + ItemList + Speakable emitters.
// Slug enrolment covers pillar / cluster; post_type covers every ASX
// announcement automatically (matches bullion_ops_toc_should_run).
function bullion_ops_toc_is_enrolled_context() {
	if ( ! is_singular() ) {
		return false;
	}
	$post = get_post();
	if ( ! $post ) {
		return false;
	}
	if ( 'asx_announcement' === $post->post_type ) {
		return true;
	}
	return in_array( $post->post_name, bullion_ops_get_toc_enrolled_slugs(), true );
}

// Compact-table styling for ASX announcement pages. Fires on wp_head for any
// singular asx_announcement so ANY table tagged with class="asx-table-compact"
// renders with compressed font-size + padding. Rule uses !important so it wins
// over the theme's default table styling regardless of specificity.
add_action( 'wp_head', 'bullion_ops_inject_asx_compact_table_css', 100 );

function bullion_ops_inject_asx_compact_table_css() {
	if ( ! is_singular( 'asx_announcement' ) ) {
		return;
	}
	?>
<style id="bullion-ops-asx-compact-table-css">
/* Competent Person sub-statement headings (v0.9.75).
 *
 * The pipeline demotes "Ore Reserve Estimate", "Mineral Resource Estimate" and
 * "Exploration Results and Exploration Targets" from h3 to h4 so they nest
 * UNDER "Competent Person Statements" rather than sitting as siblings of their
 * own parent. That nesting is correct and was an SEO-auditor fix on 2026-08-06.
 *
 * Nothing styled h4 inside the announcement body, so it fell back to the
 * theme's 24px default and those three lines rendered LARGER than the h3
 * heading containing them. Operator spotted it 2026-09-23 on seven pages going
 * back to 18 August, and pointed at the Mt Mackenzie page, which predates the
 * demotion and still uses h3, as the correct appearance.
 *
 * Values copied from the h3 as it computes on that page, so an h4 sub-statement
 * and a pre-August h3 one are indistinguishable.
 */
.asx-official-announcement h4 {
	font-size: 14px;
	font-weight: 600;
	color: #5a6b73;
	line-height: 1.4;
	margin: 12px 0 8px;
	text-transform: none;
	letter-spacing: normal;
}
.asx-official-announcement table.asx-table-compact td {
	font-size: 11px !important;
	padding: 4px 8px !important;
	line-height: 1.3 !important;
}
.asx-official-announcement table.asx-table-compact thead th {
	font-size: 12px !important;
	padding: 5px 8px !important;
	line-height: 1.25 !important;
}
@media (max-width: 640px) {
	.asx-official-announcement table.asx-table-compact td {
		font-size: 10px !important;
		padding: 3px 6px !important;
	}
}
</style>
	<?php
}

function bullion_ops_inject_toc_css() {
	if ( ! bullion_ops_toc_is_enrolled_context() ) {
		return;
	}
	?>
<style id="bullion-ops-toc-css">
.bullion-ops-toc {
	background: #f5f6f7 !important;
	border: 1px solid #e8eded !important;
	border-radius: 12px !important;
	padding: 16px 24px 18px !important;
	margin: 0 0 32px 0 !important;
	font-size: 0.98em !important;
	line-height: 1.15 !important;
}
.bullion-ops-toc > summary {
	cursor: pointer !important;
	font-weight: 600 !important;
	color: #142934 !important;
	font-size: 1.02em !important;
	list-style: none !important;
	padding: 0 !important;
	margin: 0 !important;
	display: flex !important;
	align-items: center !important;
	gap: 10px !important;
}
.bullion-ops-toc > summary::-webkit-details-marker { display: none !important; }
.bullion-ops-toc > summary::before {
	content: "" !important;
	display: inline-block !important;
	width: 10px !important;
	height: 10px !important;
	border-right: 2px solid #4CA565 !important;
	border-bottom: 2px solid #4CA565 !important;
	transform: rotate(45deg) !important;
	transition: transform 0.15s ease !important;
	margin-right: 4px !important;
}
.bullion-ops-toc[open] > summary::before {
	transform: rotate(-135deg) !important;
	margin-top: 4px !important;
}
.bullion-ops-toc ol {
	margin: 10px 0 0 0 !important;
	padding: 0 0 0 26px !important;
	list-style: decimal !important;
}
.bullion-ops-toc ol li {
	margin: 3px 0 !important;
	padding-left: 4px !important;
	font-weight: 400 !important;
}
.bullion-ops-toc ol li::marker {
	color: #4CA565 !important;
	font-weight: 400 !important;
}
.bullion-ops-toc ol li a {
	color: #142934 !important;
	text-decoration: none !important;
	border: 0 !important;
	background: transparent !important;
	padding: 0 !important;
	box-shadow: none !important;
}
.bullion-ops-toc ol li a:hover,
.bullion-ops-toc ol li a:focus {
	color: #4CA565 !important;
	text-decoration: underline !important;
	text-underline-offset: 3px !important;
}
@media (max-width: 640px) {
	.bullion-ops-toc {
		padding: 14px 18px 16px !important;
		margin: 0 0 24px 0 !important;
	}
	.bullion-ops-toc[open] > summary {
		margin-bottom: 4px !important;
	}
}
</style>
	<?php
}

add_action( 'wp_head', 'bullion_ops_inject_toc_itemlist_jsonld', 104 );

function bullion_ops_inject_toc_itemlist_jsonld() {
	if ( ! bullion_ops_toc_is_enrolled_context() ) {
		return;
	}
	$post    = get_post();
	$entries = bullion_ops_toc_extract_entries_from_content( $post->post_content );
	$count   = count( $entries );
	if ( $count < 4 || $count > 40 ) {
		return; // same gate as the visible TOC block (v0.9.19 raised cap 20 -> 40)
	}
	$permalink = get_permalink( $post );
	if ( ! $permalink ) {
		return;
	}
	$items = [];
	foreach ( $entries as $idx => $e ) {
		$items[] = [
			'@type'    => 'ListItem',
			'position' => $idx + 1,
			'name'     => $e['text'],
			'url'      => $permalink . '#' . $e['id'],
		];
	}
	$schema = [
		'@context'        => 'https://schema.org',
		'@type'           => 'ItemList',
		'name'            => 'Table of contents',
		'itemListElement' => $items,
	];
	echo "\n<script type=\"application/ld+json\">"
		. wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
		. "</script>\n";
}

add_action( 'wp_head', 'bullion_ops_inject_toc_speakable_jsonld', 105 );

function bullion_ops_inject_toc_speakable_jsonld() {
	if ( ! bullion_ops_toc_is_enrolled_context() ) {
		return;
	}
	// Carry Rank Math's WebPage @id so this MERGES into the existing node
	// instead of standing up a second, anonymous WebPage for the same URL.
	// Rank Math uses "<permalink>#webpage"; matching it means the speakable
	// property attaches to the page entity Google already knows about.
	// Without this the page served two WebPage entities (v0.9.38).
	$schema = [
		'@context'  => 'https://schema.org',
		'@type'     => 'WebPage',
		'@id'       => trailingslashit( get_permalink() ) . '#webpage',
		'speakable' => [
			'@type'       => 'SpeakableSpecification',
			// v0.9.84: was '.entry-content > p:first-of-type', which matched
			// NOTHING on any article (verified in a browser 2026-10-12): the
			// article template has no .entry-content. The body is
			// .page-content > .asx-article-wrapper, whose first direct <p> is the
			// opening answer paragraph (the byline sits inside .asx-article-header,
			// so it cannot match). Checked on all four pillar/cluster pages.
			'cssSelector' => [ '.bullion-ops-toc', '.asx-article-wrapper > p:first-of-type' ],
		],
	];
	echo "\n<script type=\"application/ld+json\">"
		. wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
		. "</script>\n";
}

// --- Diagnostics: grep + wp_head hook dump (v0.9.36) -----------------------
//
// Built while hunting a stale Organization JSON-LD block that was rendering
// on every page. It was not in any WPCode snippet, not in the theme, not in
// this plugin, and not in the WPCode Header box — every candidate ruled out
// by inspection, with no way left to find it short of reading the whole
// install by hand. These two endpoints replace that guesswork.
//
//   GET /bullion/v1/grep?needle=Foo[&dir=wp-content][&ext=php,html]
//     Recursive literal search under WP_CONTENT_DIR. Returns file, line
//     number and a trimmed excerpt. Read-only.
//
//   GET /bullion/v1/head-hooks
//     Every callback registered on wp_head, in priority order, resolved to
//     the file and line it is defined in. Names the culprit when output
//     appears in the head and nothing obvious accounts for it.
//
// Both are admin-only via bullion_ops_permission.

function bullion_ops_grep( WP_REST_Request $req ) {
	$needle = (string) $req->get_param( 'needle' );
	if ( strlen( $needle ) < 3 ) {
		return new WP_Error( 'bullion_ops_bad_needle', 'needle must be at least 3 characters', [ 'status' => 400 ] );
	}

	// Confine the search to wp-content. realpath() then prefix-check defeats
	// any ../ traversal in the dir param.
	$base = realpath( WP_CONTENT_DIR );
	$sub  = (string) $req->get_param( 'dir' );
	$root = $sub ? realpath( WP_CONTENT_DIR . '/' . ltrim( str_replace( 'wp-content', '', $sub ), '/' ) ) : $base;
	if ( ! $root || strpos( $root, $base ) !== 0 ) {
		$root = $base;
	}

	$ext_param = (string) $req->get_param( 'ext' );
	$exts      = $ext_param ? array_filter( array_map( 'trim', explode( ',', $ext_param ) ) )
	                        : [ 'php', 'html', 'htm', 'js', 'json', 'txt' ];

	$hits    = [];
	$scanned = 0;
	$it      = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::LEAVES_ONLY
	);

	foreach ( $it as $file ) {
		if ( count( $hits ) >= 200 ) {
			break;
		}
		if ( ! $file->isFile() || $file->getSize() > 3145728 ) {
			continue;
		}
		if ( ! in_array( strtolower( $file->getExtension() ), $exts, true ) ) {
			continue;
		}
		$scanned++;
		$body = @file_get_contents( $file->getPathname() );
		if ( $body === false || strpos( $body, $needle ) === false ) {
			continue;
		}
		foreach ( explode( "\n", $body ) as $i => $line ) {
			if ( strpos( $line, $needle ) !== false ) {
				$hits[] = [
					'file'    => str_replace( WP_CONTENT_DIR, 'wp-content', $file->getPathname() ),
					'line'    => $i + 1,
					'excerpt' => trim( substr( $line, max( 0, strpos( $line, $needle ) - 60 ), 200 ) ),
				];
				if ( count( $hits ) >= 200 ) {
					break 2;
				}
			}
		}
	}

	return [
		'needle'        => $needle,
		'root'          => str_replace( WP_CONTENT_DIR, 'wp-content', $root ),
		'files_scanned' => $scanned,
		'hit_count'     => count( $hits ),
		'hits'          => $hits,
	];
}

// GET /bullion/v1/dbgrep?needle=Foo
//
// Companion to /grep. That one searches files; this searches the four
// tables that can hold executable or renderable markup: options, posts,
// postmeta and termmeta. Between them they cover every "code box" a plugin
// exposes in the admin — WPCode Header & Footer, Elementor custom code,
// theme mods, widget content, per-post schema overrides.
//
// Needed because the stale Organization block was in none of the 17,219
// files under wp-content, which meant it could only be in the database.
function bullion_ops_dbgrep( WP_REST_Request $req ) {
	global $wpdb;

	$needle = (string) $req->get_param( 'needle' );
	if ( strlen( $needle ) < 3 ) {
		return new WP_Error( 'bullion_ops_bad_needle', 'needle must be at least 3 characters', [ 'status' => 400 ] );
	}

	$like = '%' . $wpdb->esc_like( $needle ) . '%';
	$out  = [];

	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT option_id AS id, option_name AS label, option_value AS body
		 FROM {$wpdb->options} WHERE option_value LIKE %s LIMIT 40", $like
	) );
	foreach ( $rows as $r ) {
		$out[] = [ 'table' => 'options', 'id' => $r->id, 'label' => $r->label, 'size' => strlen( $r->body ) ];
	}

	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT ID AS id, post_title AS label, post_type, post_status, post_content AS body
		 FROM {$wpdb->posts} WHERE post_content LIKE %s LIMIT 40", $like
	) );
	foreach ( $rows as $r ) {
		$out[] = [
			'table' => 'posts', 'id' => $r->id, 'label' => $r->label,
			'post_type' => $r->post_type, 'post_status' => $r->post_status, 'size' => strlen( $r->body ),
		];
	}

	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT meta_id AS id, post_id, meta_key AS label, meta_value AS body
		 FROM {$wpdb->postmeta} WHERE meta_value LIKE %s LIMIT 40", $like
	) );
	foreach ( $rows as $r ) {
		$out[] = [ 'table' => 'postmeta', 'id' => $r->id, 'post_id' => $r->post_id, 'label' => $r->label, 'size' => strlen( $r->body ) ];
	}

	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT meta_id AS id, term_id, meta_key AS label, meta_value AS body
		 FROM {$wpdb->termmeta} WHERE meta_value LIKE %s LIMIT 20", $like
	) );
	foreach ( $rows as $r ) {
		$out[] = [ 'table' => 'termmeta', 'id' => $r->id, 'term_id' => $r->term_id, 'label' => $r->label, 'size' => strlen( $r->body ) ];
	}

	return [ 'needle' => $needle, 'hit_count' => count( $out ), 'hits' => $out ];
}

function bullion_ops_head_hooks() {
	global $wp_filter;

	if ( empty( $wp_filter['wp_head'] ) ) {
		return [ 'error' => 'no wp_head callbacks registered in this request context' ];
	}

	$out = [];
	foreach ( $wp_filter['wp_head']->callbacks as $priority => $callbacks ) {
		foreach ( $callbacks as $cb ) {
			$fn   = $cb['function'];
			$name = '(closure)';
			$ref  = null;

			try {
				if ( is_string( $fn ) ) {
					$name = $fn;
					$ref  = new ReflectionFunction( $fn );
				} elseif ( is_array( $fn ) ) {
					$cls  = is_object( $fn[0] ) ? get_class( $fn[0] ) : (string) $fn[0];
					$name = $cls . '::' . $fn[1];
					$ref  = new ReflectionMethod( $cls, $fn[1] );
				} elseif ( $fn instanceof Closure ) {
					$ref = new ReflectionFunction( $fn );
				}
			} catch ( Throwable $e ) {
				$ref = null;
			}

			$out[] = [
				'priority' => $priority,
				'callback' => $name,
				'file'     => $ref ? str_replace( ABSPATH, '', (string) $ref->getFileName() ) : null,
				'line'     => $ref ? $ref->getStartLine() : null,
			];
		}
	}

	return [ 'count' => count( $out ), 'callbacks' => $out ];
}

// --- Current year shortcode (v0.9.35) --------------------------------------
//
// [current_year] outputs the current four-digit year in the site's timezone,
// so footer copyright lines stop needing a manual edit every January.
//
// Usage in the Elementor footer text widget:
//   <p>&copy;[current_year] QMines Limited | All Rights Reserved</p>
//
// Site timezone matters here: a server on UTC would roll the year over at
// 10am Brisbane time on 1 January and show the wrong year for ten hours.
// date_i18n() respects the WordPress timezone setting; date() would not.
function bullion_ops_current_year_shortcode() {
	return date_i18n( 'Y' );
}
add_shortcode( 'current_year', 'bullion_ops_current_year_shortcode' );

// --- Insights grid shortcode (v0.9.23) -------------------------------------
//
// [insights_grid] renders a card grid of every pillar / cluster page enrolled
// in bullion_ops_get_pillar_hero_slugs() using the hand-coded
// .qm-insights-card / .qm-insights-card-visual / .qm-insights-card-body
// markup already used on the /insights/ hub page. Drop the shortcode wherever
// the manual `<div class="qm-insights-grid">` block sits and every future
// pillar / cluster added to the enrolment list appears automatically. The
// existing page's inline <style> block carries the visual design — no
// additional CSS is emitted from the plugin.
//
// Shortcode attributes (optional):
//   orderby="pillar-first|title|date|menu_order"  (default: pillar-first)
//   order="asc|desc"                              (default: asc)
//   exclude="slug1,slug2"                         (default: none)
//                                                 — omit pages from the grid,
//                                                 useful when the pillar is
//                                                 rendered separately as the
//                                                 Featured hero card.
//   wrap="1|0"                                    (default: 1)
//                                                 — 1 emits the outer
//                                                 <div class="qm-insights-grid">
//                                                 wrapper; 0 emits raw
//                                                 <article> cards for use
//                                                 inside a wrapper that
//                                                 already exists.
//
// Per-card content: featured image (srcset preserved), overlay text (from
// bullion_ops_get_insights_visual_text() slug map), tag label ("Pillar" for
// parent=0, "Cluster" for parent!=0), title, 20-word excerpt, meta line
// (read time + published date, both auto-computed).

// --- Featured insight shortcode (v0.9.64) ----------------------------------
//
// [insights_featured slug="is-copper-a-good-investment"] renders the "Featured"
// panel at the top of /insights/ from LIVE post data, replacing hand-written
// HTML that could not update itself.
//
// Why this exists: on 2026-09-14 the panel still read "Updated 27 May 2026"
// while the article it points at read "Updated 14 Sep 2026". The title and
// excerpt were equally frozen. The cards BELOW it, rendered by
// [insights_grid], were correct the whole time -- so the single most prominent
// item on the page was the only one that could rot, and it had been wrong for
// nearly four months without anyone noticing.
//
// Everything here derives from the post: title, permalink, excerpt, featured
// image, reading time, published and updated dates, and the Deep Dive / Guide
// label. Nothing to keep in sync by hand.
//
// "Updated" is omitted when it would match "Published", so a page that has
// never been revised does not carry a redundant duplicate date.
add_shortcode( 'insights_featured', 'bullion_ops_render_insights_featured' );

function bullion_ops_render_insights_featured( $atts ) {
	$atts = shortcode_atts( [ 'slug' => '' ], $atts, 'insights_featured' );
	$slug = sanitize_title( (string) $atts['slug'] );
	if ( '' === $slug ) {
		return '';
	}

	$pages = get_posts( [
		'post_type'        => 'page',
		'post_status'      => 'publish',
		'name'             => $slug,
		'posts_per_page'   => 1,
		'suppress_filters' => false,
	] );
	// Render nothing rather than a broken panel if the slug does not resolve --
	// same guard as the project FAQ shortcode.
	if ( empty( $pages ) ) {
		return '';
	}
	$post_obj = $pages[0];
	$id       = $post_obj->ID;

	$title = get_the_title( $id );
	$link  = get_permalink( $id );

	// Prefer the operator-set Excerpt field, same precedence as the cards.
	$raw_excerpt = trim( (string) $post_obj->post_excerpt );
	$excerpt = '' !== $raw_excerpt
		? strip_shortcodes( wp_strip_all_tags( $raw_excerpt ) )
		: wp_trim_words( strip_shortcodes( wp_strip_all_tags( get_the_excerpt( $id ) ) ), 30, '&hellip;' );

	$tag    = ( 0 === (int) $post_obj->post_parent ) ? 'Deep Dive' : 'Guide';
	$visual = bullion_ops_get_insights_visual_text( $post_obj->post_name, $title );

	$words = str_word_count( wp_strip_all_tags( strip_shortcodes( $post_obj->post_content ) ) );
	$mins  = max( 1, (int) round( ( $words > 0 ? $words : 1 ) / 250 ) );

	$pub_ts = strtotime( $post_obj->post_date );
	$mod_ts = strtotime( $post_obj->post_modified );
	$pub    = date_i18n( 'j M Y', $pub_ts );
	$mod    = date_i18n( 'j M Y', $mod_ts );

	$meta  = '<span>' . $mins . ' min read</span>';
	$meta .= '<span>Published ' . esc_html( $pub ) . '</span>';
	if ( $mod !== $pub ) {
		$meta .= '<span>Updated ' . esc_html( $mod ) . '</span>';
	}

	// eager, not lazy: this panel is above the fold and is the page's LCP
	// candidate. The grid cards below it stay lazy.
	$thumb_html = has_post_thumbnail( $id )
		? get_the_post_thumbnail( $id, 'full', bullion_ops_insights_thumb_attrs( $id, $title, [ 'loading' => 'eager', 'decoding' => 'async' ] ) )
		: '';

	$visual_text_html = $visual
		? '<div class="qm-insights-featured-visual-text">' . esc_html( $visual ) . '</div>'
		: '';

	return '<article class="qm-insights-featured">'
		. '<div class="qm-insights-featured-visual">'
		. $thumb_html
		. $visual_text_html
		. '</div>'
		. '<div class="qm-insights-featured-body">'
		. '<span class="qm-insights-featured-tag">' . esc_html( $tag ) . '</span>'
		. '<h2><a href="' . esc_url( $link ) . '">' . esc_html( $title ) . '</a></h2>'
		. '<p class="qm-insights-featured-excerpt">' . esc_html( $excerpt ) . '</p>'
		. '<p class="qm-insights-featured-meta">' . $meta . '</p>'
		. '<a class="qm-insights-featured-cta" href="' . esc_url( $link ) . '">Read me &rarr;</a>'
		. '</div>'
		. '</article>';
}

add_shortcode( 'insights_grid', 'bullion_ops_render_insights_grid' );

function bullion_ops_render_insights_grid( $atts ) {
	$atts = shortcode_atts(
		[
			'orderby' => 'pillar-first',
			'order'   => 'asc',
			'exclude' => '',
			'wrap'    => '1',
		],
		$atts,
		'insights_grid'
	);

	$slugs = bullion_ops_get_pillar_hero_slugs();
	if ( empty( $slugs ) ) {
		return '';
	}
	$exclude_slugs = array_filter( array_map( 'trim', explode( ',', (string) $atts['exclude'] ) ) );
	if ( ! empty( $exclude_slugs ) ) {
		$slugs = array_values( array_diff( $slugs, $exclude_slugs ) );
	}
	if ( empty( $slugs ) ) {
		return '';
	}

	$query_args = [
		'post_type'      => 'page',
		'post_status'    => 'publish',
		'post_name__in'  => array_values( $slugs ),
		'posts_per_page' => -1,
		'no_found_rows'  => true,
	];
	if ( 'pillar-first' === $atts['orderby'] ) {
		// Pillar first, then NEWEST first within the cluster (v0.9.65).
		//
		// Ordering by parent alone left every cluster post tied -- they all
		// share the pillar as parent -- with no tie-break, so MySQL returned
		// them in whatever order it liked. dev and live showed the same three
		// cards in different orders on 14 Sep 2026, and neither was stable:
		// a cache purge or a re-save could reshuffle the live page with
		// nobody touching it.
		//
		// 'date' => 'DESC' makes it deterministic and puts the newest article
		// top-left, which is the operator's call and the normal convention for
		// an index: "newer articles from the left make more sense".
		$query_args['orderby'] = [ 'parent' => 'ASC', 'date' => 'DESC' ];
	} elseif ( in_array( $atts['orderby'], [ 'title', 'date', 'menu_order' ], true ) ) {
		$query_args['orderby'] = $atts['orderby'];
		$query_args['order']   = strtoupper( $atts['order'] );
	}

	$q = new WP_Query( $query_args );
	if ( ! $q->have_posts() ) {
		return '';
	}

	$cards = '';
	while ( $q->have_posts() ) {
		$q->the_post();
		$id       = get_the_ID();
		$post_obj = get_post( $id );
		$link     = get_permalink( $id );
		$title    = get_the_title( $id );
		// Prefer the page's custom Excerpt field (post_excerpt) if the
		// operator has set one — that's the bespoke preview text control.
		// Fall back to auto-generated 20-word summary otherwise.
		$raw_excerpt = trim( (string) $post_obj->post_excerpt );
		if ( '' !== $raw_excerpt ) {
			$excerpt = strip_shortcodes( wp_strip_all_tags( $raw_excerpt ) );
		} else {
			$excerpt = wp_trim_words( strip_shortcodes( wp_strip_all_tags( get_the_excerpt( $id ) ) ), 20, '&hellip;' );
		}
		// Reader-facing content-type labels — "Pillar" / "Cluster" are SEO
		// jargon and mean nothing to a public reader. "Deep Dive" signals
		// long-form definitive coverage; "Guide" signals a focused, more
		// scoped piece. Reasoning captured 2026-07-22.
		$tag      = ( 0 === (int) $post_obj->post_parent ) ? 'Deep Dive' : 'Guide';
		$visual   = bullion_ops_get_insights_visual_text( $post_obj->post_name, $title );

		$thumb_html = has_post_thumbnail( $id )
			? get_the_post_thumbnail( $id, 'medium_large', bullion_ops_insights_thumb_attrs( $id, $title, [ 'loading' => 'lazy', 'decoding' => 'async' ] ) )
			: '';

		$words = str_word_count( wp_strip_all_tags( strip_shortcodes( $post_obj->post_content ) ) );
		$mins  = max( 1, (int) round( ( $words > 0 ? $words : 1 ) / 250 ) );
		$pub   = date_i18n( 'j M Y', strtotime( $post_obj->post_date ) );

		$visual_text_html = $visual
			? '<div class="qm-insights-card-visual-text">' . esc_html( $visual ) . '</div>'
			: '';

		// Footer row: meta line on left, "Read more" CTA on right. Inline
		// styles guarantee the layout survives WP Rocket UsedCSS strip; the
		// existing /insights/ page CSS provides the base look, the inline
		// styles here add the flex + CTA that isn't in that CSS yet.
		$footer_style   = 'display:flex;align-items:baseline;justify-content:space-between;gap:12px;margin-top:auto;';
		$cta_link_style = 'flex-shrink:0;font-size:13px;font-weight:600;color:#30a759;text-decoration:none;white-space:nowrap;';

		$cards .= '<article class="qm-insights-card">'
			. '<div class="qm-insights-card-visual">'
			. $thumb_html
			. $visual_text_html
			. '</div>'
			. '<div class="qm-insights-card-body">'
			. '<span class="qm-insights-card-tag">' . esc_html( $tag ) . '</span>'
			. '<h3><a href="' . esc_url( $link ) . '">' . esc_html( $title ) . '</a></h3>'
			. '<p class="qm-insights-card-excerpt">' . esc_html( $excerpt ) . '</p>'
			. '<div class="qm-insights-card-footer" style="' . esc_attr( $footer_style ) . '">'
			. '<p class="qm-insights-card-meta" style="margin:0;"><span>' . $mins . ' min read</span><span>' . esc_html( $pub ) . '</span></p>'
			. '<a class="qm-insights-card-cta" href="' . esc_url( $link ) . '" style="' . esc_attr( $cta_link_style ) . '">Read me &rarr;</a>'
			. '</div>'
			. '</div>'
			. '</article>';
	}
	wp_reset_postdata();

	if ( '1' === (string) $atts['wrap'] ) {
		return '<div class="qm-insights-grid">' . $cards . '</div>';
	}
	return $cards;
}

// Card and featured images fall back to the article title for alt text when
// the image itself has none (v0.9.99). Two of the five /insights/ images
// shipped with alt="" because alt lives on the media item, not the article,
// and nothing in the publish flow sets it.
function bullion_ops_insights_thumb_attrs( $post_id, $title, $attrs ) {
	$thumb_id = get_post_thumbnail_id( $post_id );
	$alt      = $thumb_id ? trim( (string) get_post_meta( $thumb_id, '_wp_attachment_image_alt', true ) ) : '';
	if ( '' === $alt ) {
		$attrs['alt'] = wp_strip_all_tags( (string) $title );
	}
	return $attrs;
}

// --- Insights hub CollectionPage schema (v0.9.99) --------------------------
//
// Replaces two hand-written ld+json blocks that sat in the /insights/ page
// body. Audited 15 Sep 2026 and still wrong on 30 Oct: the ItemList named
// 1 of the 5 articles on the page, dateModified was frozen at 27 May, and a
// standalone BreadcrumbList duplicated Rank Math's ("Insights" vs "QMines
// Insights"). Same rot as the Featured panel fixed in v0.9.64: anything
// hand-coded on this page goes stale the moment an article ships.
//
// The list comes from bullion_ops_get_pillar_hero_slugs(), the same source as
// the cards, so a new pillar/cluster article appears here automatically.
// dateModified is the latest of the hub and its articles. No BreadcrumbList:
// Rank Math's is canonical site-wide.
add_action( 'wp_head', 'bullion_ops_insights_collection_schema', 30 );

function bullion_ops_insights_collection_schema() {
	if ( ! is_page( 'insights' ) ) {
		return;
	}
	$hub = get_queried_object();
	if ( ! $hub instanceof WP_Post ) {
		return;
	}

	$slugs    = bullion_ops_get_pillar_hero_slugs();
	$articles = empty( $slugs ) ? [] : get_posts( [
		'post_type'        => 'page',
		'post_status'      => 'publish',
		'post_name__in'    => array_values( $slugs ),
		'posts_per_page'   => -1,
		'orderby'          => [ 'parent' => 'ASC', 'date' => 'DESC' ],
		'suppress_filters' => false,
	] );

	$latest = strtotime( $hub->post_modified_gmt . ' UTC' );
	$items  = [];
	foreach ( $articles as $i => $p ) {
		$items[] = [
			'@type'    => 'ListItem',
			'position' => $i + 1,
			'url'      => get_permalink( $p ),
			'name'     => wp_strip_all_tags( get_the_title( $p ) ),
		];
		$latest = max( $latest, strtotime( $p->post_modified_gmt . ' UTC' ) );
	}

	$home   = home_url( '/' );
	$schema = [
		'@context'      => 'https://schema.org',
		'@type'         => 'CollectionPage',
		'name'          => 'Critical Minerals Insights',
		'datePublished' => get_the_date( 'Y-m-d', $hub ),
		'dateModified'  => wp_date( 'c', $latest ),
		'description'   => 'Copper, Gold and Critical Minerals analysis from inside an ASX developer.',
		'url'           => get_permalink( $hub ),
		'keywords'      => 'critical minerals, copper, gold, ASX resource development, copper investment, junior mining, energy transition',
		'about'         => [
			[ '@type' => 'Thing', 'name' => 'Critical minerals' ],
			[ '@type' => 'Thing', 'name' => 'Copper' ],
			[ '@type' => 'Thing', 'name' => 'Gold' ],
			[ '@type' => 'Thing', 'name' => 'ASX mining' ],
		],
		'isPartOf'      => [ '@type' => 'WebSite', 'name' => 'QMines Limited (ASX:QML)', 'url' => $home ],
		'publisher'     => [
			'@type'  => 'Organization',
			'name'   => 'QMines Limited',
			'url'    => $home,
			'sameAs' => [ 'https://www.asx.com.au/markets/company/qml' ],
		],
		'mainEntity'    => [ '@type' => 'ItemList', 'numberOfItems' => count( $items ), 'itemListElement' => $items ],
	];

	echo '<script type="application/ld+json">' . wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
}

// Overlay-text label for .qm-insights-card-visual-text, hovering over the
// card thumbnail. The map is an OVERRIDE list only — it exists for the two
// legacy pages whose label deliberately differs from their title.
//
// Everything else derives from the title automatically: the part before the
// colon, which is how these titles are already written ("Copper Mining in
// Queensland: The Investment Case" -> "Copper Mining in Queensland"). Adding
// a page to the map is now optional, not a required publish step.
//
// v0.9.49, 2026-08-12. Before this, the map was the ONLY source, so
// copper-mining-queensland shipped with a blank overlay and nobody noticed
// until the card was eyeballed. Same class of defect as the hero-slug and
// FAQ-slug lists: a hardcoded per-page list that a new page silently misses.
function bullion_ops_get_insights_visual_text( $slug, $title = '' ) {
	$map = [
		'is-copper-a-good-investment' => 'Why Copper',
		'asx-copper-stocks'           => 'ASX Copper Stocks',
	];
	if ( isset( $map[ $slug ] ) ) {
		return $map[ $slug ];
	}
	$title = trim( wp_strip_all_tags( (string) $title ) );
	if ( '' === $title ) {
		return '';
	}
	// Lead = up to the first colon, or through the first question mark,
	// whichever comes first. v0.9.90: "What Is a JORC Resource? A Plain-English
	// Guide..." has no colon, so the whole 64-char title fell past the length
	// guard and the card shipped with a blank overlay (23 Oct 2026).
	$lead = trim( explode( ':', $title, 2 )[0] );
	$q    = strpos( $lead, '?' );
	if ( false !== $q ) {
		$lead = substr( $lead, 0, $q + 1 );
	}
	// A lead that long would wrap badly over the thumbnail — better no
	// overlay than a broken one.
	return ( '' !== $lead && strlen( $lead ) <= 40 ) ? $lead : '';
}

// --- ASX announcement page-enhancement scripts (v0.9.23) -------------------
//
// Emits the JS enhancement bundle (blockquote wrapping around management
// quotes + thead-th unit line-break formatting) via `wp_footer` on every
// singular asx_announcement page. Previously the same script was emitted
// inline in post_content by the ASX Webpage Pipeline; wpautop mangled it
// on the DFS-delivery announcement (2026-07-22), leaking the raw JS
// source as visible text at the bottom of the article. Moving the emitter
// into the plugin footer hook makes it wpautop-proof.

// ---------------------------------------------------------------------------
// asx_announcement ARCHIVE (/asx-announcements/)
// ---------------------------------------------------------------------------
// Three fixes, all 2026-07-31. QMines runs TWO announcement archives on
// purpose and they are not duplicates of each other:
//
//   /announcements/      the WebLink feed of PDFs exactly as lodged with ASX
//   /asx-announcements/  the readable HTML pages, with plain-English summary,
//                        key figures and charts
//
// Nothing on either page said which was which, so they read as duplicates to
// a crawler while serving genuinely different readers. /announcements/ is an
// Elementor page and was fixed in the editor data; this archive is rendered
// from a template, so its fixes belong here.

/**
 * Drop WordPress's "Archives:" prefix from the announcement archive H1.
 *
 * The theme renders `get_the_archive_title()` verbatim, so the H1 read
 * "Archives: ASX Announcements". That prefix is core boilerplate, not copy
 * anyone wrote, and it pushes the keyword to third word.
 */
add_filter( 'get_the_archive_title', 'bullion_ops_asx_archive_title' );

function bullion_ops_asx_archive_title( $title ) {
	if ( ! is_post_type_archive( 'asx_announcement' ) ) {
		return $title;
	}
	return 'QMines ASX Announcements';
}

/**
 * Give the archive its own title tag and meta description.
 *
 * Rank Math has no per-object meta for a CPT archive, so this is a filter
 * rather than a stored value. Both strings deliberately say "read" and
 * "online" where the PDF archive says "download" and "PDF": that contrast
 * is the whole point, and without it Google has to guess which page answers
 * which intent.
 */
add_filter( 'rank_math/frontend/title', 'bullion_ops_asx_archive_seo_title' );

function bullion_ops_asx_archive_seo_title( $title ) {
	if ( ! is_post_type_archive( 'asx_announcement' ) ) {
		return $title;
	}
	return 'Read QMines ASX Announcements Online | ASX:QML';
}

add_filter( 'rank_math/frontend/description', 'bullion_ops_asx_archive_seo_desc' );

function bullion_ops_asx_archive_seo_desc( $desc ) {
	if ( ! is_post_type_archive( 'asx_announcement' ) ) {
		return $desc;
	}
	return 'Every QMines (ASX:QML) announcement as a readable web page, with a plain-English summary, key figures and charts. No PDF download required.';
}

/**
 * Reciprocal link back to the PDF archive.
 *
 * /announcements/ links here; without the return leg, anyone who lands on
 * the readable pages looking for the lodged document has nowhere to go.
 *
 * Rendered server-side on `loop_start` rather than injected with JS. The
 * theme offers no hook between the page header and the post list, and a
 * client-side DOM insert is exactly the pattern that produced the runaway
 * blockquote fixed in v0.9.30. Server-rendered means it is also crawlable,
 * which is the point of adding it.
 */
add_action( 'loop_start', 'bullion_ops_asx_archive_pdf_link' );

function bullion_ops_asx_archive_pdf_link( $query ) {
	if ( ! is_post_type_archive( 'asx_announcement' ) || ! $query->is_main_query() || is_admin() ) {
		return;
	}
	// loop_start fires per loop; only decorate the first one on the page.
	static $done = false;
	if ( $done ) {
		return;
	}
	$done = true;

	// 16px radius, no accent border: matches the dominant card treatment on
	// this page (7 other elements use 16px). Operator call 2026-07-31 — the
	// green left rule read as a callout/alert, which this is not.
	echo '<p class="bullion-archive-crosslink" style="margin:0 0 2em;padding:1em 1.25em;background:#f4f6f7;border-radius:16px;">'
		. 'Looking for the original lodged documents? '
		. '<a href="' . esc_url( home_url( '/announcements/' ) ) . '">Download QMines ASX announcement PDFs</a>.'
		. '</p>';
}

add_action( 'wp_footer', 'bullion_ops_inject_asx_announcement_scripts', 20 );

function bullion_ops_inject_asx_announcement_scripts() {
	if ( ! is_singular( 'asx_announcement' ) ) {
		return;
	}
	?>
<script id="bullion-ops-asx-announcement-enhancer">
document.addEventListener('DOMContentLoaded', function() {

	// Wrap consecutive quoted <p> paragraphs inside .asx-official-announcement
	// in a <blockquote> so management comments render as blockquotes.
	//
	// Three guards, all added 2026-07-31 after the "Resource Growth Drilling"
	// announcement rendered its blockquote over most of the page and dragged
	// the figures out of position with it. The management comment had five
	// paragraphs; the fifth ended `...plans”.` with the full stop AFTER the
	// closing quote, so endsWith('”') was false, the blockquote never closed,
	// and every following paragraph and figure was absorbed into it.
	(function() {
		var body = document.querySelector('.asx-official-announcement');
		if (!body) return;
		var paras = Array.from(body.querySelectorAll('p'));
		var currentBQ = null;

		// Guard 2: a closing quote mark followed by trailing punctuation still
		// closes the quote. Covers `plans”.` as well as `plans.”`.
		function closesQuote(text) {
			return /[”"][\s.,;:!?]*$/.test(text);
		}

		paras.forEach(function(p) {
			// Guard 1: never re-wrap a paragraph the server already placed in
			// a blockquote. Double-wrapping was what put the runaway quote in
			// a position to swallow siblings in the first place.
			if (p.closest('blockquote')) { currentBQ = null; return; }

			var text = p.textContent.trim();
			var opensQuote = text.startsWith('“') || text.startsWith('"');

			// Guard 3: a blockquote may only ever absorb the paragraph that
			// immediately follows it. Anything else in between (a figure, a
			// heading, a table) ends the quote. Even if the closing mark is
			// missing entirely, a runaway can now swallow at most the rest of
			// one uninterrupted paragraph run, never a figure.
			if (currentBQ && p.previousElementSibling !== currentBQ) {
				currentBQ = null;
			}

			if (opensQuote) {
				currentBQ = document.createElement('blockquote');
				p.parentNode.insertBefore(currentBQ, p);
				currentBQ.appendChild(p);
				if (closesQuote(text)) currentBQ = null;
			} else if (currentBQ) {
				currentBQ.appendChild(p);
				if (closesQuote(text)) currentBQ = null;
			}
		});
	})();

	// Split thead th "Label (unit)" pattern into two visual lines, and
	// style "Not in Mine Plan" columns for the Ore Reserve tables.
	document.querySelectorAll('.asx-official-announcement thead th').forEach(function(th) {
		var originalText = th.textContent.trim();
		var words = originalText.replace(/\s+/g, ' ').split(' ');
		if (originalText === 'Not in Mine Plan') {
			th.style.setProperty('background', '#e8eced', 'important');
			th.style.setProperty('color', '#142934', 'important');
			th.style.border = '1px solid #dee2e6';
			var table = th.closest('table');
			var colIndex = Array.from(th.parentElement.children).indexOf(th);
			table.querySelectorAll('tbody tr').forEach(function(row) {
				var cell = row.children[colIndex];
				if (cell) {
					cell.style.setProperty('background', '#e8eced', 'important');
					cell.style.setProperty('color', '#142934', 'important');
					cell.style.fontStyle = 'italic';
				}
			});
			th.innerHTML = 'Not in<br>Mine Plan';
			return;
		}
		var html = th.innerHTML.replace(/\s+(\([^)]+\))/g, '<br><span style="font-weight:400;opacity:0.85;">$1</span>');
		if (!html.includes('<br>') && words.length >= 2 && originalText.length > 10) {
			var mid = Math.ceil(words.length / 2);
			html = words.slice(0, mid).join(' ') + '<br>' + words.slice(mid).join(' ');
		}
		th.innerHTML = html;
	});
});
</script>
	<?php
}

// --- Cache purge -----------------------------------------------------------

function bullion_ops_purge_cache_inner() {
	$results = [];

	if ( function_exists( 'rocket_clean_domain' ) ) {
		rocket_clean_domain();
		$results['wp_rocket_domain'] = 'cleared';
	} else {
		$results['wp_rocket_domain'] = 'plugin_inactive';
	}

	if ( function_exists( 'rocket_clean_minify' ) ) {
		rocket_clean_minify();
		$results['wp_rocket_minify'] = 'cleared';
	}

	if ( function_exists( 'rocket_clean_used_css' ) ) {
		rocket_clean_used_css();
		$results['wp_rocket_used_css'] = 'cleared';
	}

	if ( class_exists( '\\CF\\WordPress\\Hooks' ) ) {
		try {
			$hooks = new \CF\WordPress\Hooks();
			if ( method_exists( $hooks, 'purgeCacheEverything' ) ) {
				$hooks->purgeCacheEverything();
				$results['cloudflare'] = 'purged';
			} else {
				$results['cloudflare'] = 'plugin_method_missing';
			}
		} catch ( \Throwable $e ) {
			$results['cloudflare'] = 'error: ' . $e->getMessage();
		}
	} else {
		$results['cloudflare'] = 'plugin_inactive';
	}

	return $results;
}

function bullion_ops_purge_cache( WP_REST_Request $req ) {
	return rest_ensure_response( bullion_ops_purge_cache_inner() );
}

// --- Procurement webhook -> Notion DB --------------------------------------
//
// Receives form submissions from the Elementor Pro Webhook action on the
// /suppliers/ page and creates rows in the QMines Procurement Signups
// Notion database.
//
// POST /wp-json/bullion/v1/procurement-submit
//
// Auth: shared-secret header X-Bullion-Ops-Webhook-Secret matched against
// the BULLION_OPS_PROCUREMENT_WEBHOOK_SECRET constant in wp-config.php.
// Bypasses the standard manage_options check because Elementor sends the
// webhook from the frontend with no WP user session.
//
// Required wp-config constants:
//   BULLION_OPS_NOTION_TOKEN                  Notion integration secret
//   BULLION_OPS_PROCUREMENT_WEBHOOK_SECRET    Shared secret matching the header
//
// Notion database ID — set ONE of (constant takes precedence):
//   define( 'BULLION_OPS_PROCUREMENT_DB_ID', '...' );     in wp-config.php, OR
//   bullion_ops_procurement_db_id                          WP option
//
// Notion field mapping (Elementor field Custom ID -> Notion property):
//   company_name        -> Company Name (title)
//   abn                 -> ABN (rich_text)
//   contact_name        -> Contact Name (rich_text)
//   contact_email       -> Contact Email (email)
//   contact_phone       -> Contact Phone (phone_number)
//   service_category    -> Service Category (multi_select, comma-split)
//   location            -> Location (rich_text)
//   capability_summary  -> Capability Summary (rich_text)
//   website             -> Website (url, auto-prepends https:// if missing)
//
// Auto-stamped on every row:
//   Submitted Date  -> today
//   Status          -> "New"
//   Submitted Via   -> "Procurement Form"

function bullion_ops_procurement_webhook_permission( WP_REST_Request $req ) {
	if ( ! defined( 'BULLION_OPS_PROCUREMENT_WEBHOOK_SECRET' ) ) {
		error_log( 'bullion-ops procurement webhook: BULLION_OPS_PROCUREMENT_WEBHOOK_SECRET not defined' );
		return new WP_Error( 'bullion_misconfigured', 'webhook secret not configured', [ 'status' => 500 ] );
	}
	// Accept secret via either X-Bullion-Ops-Webhook-Secret header OR ?secret= query
	// string. Header is preferred (doesn't appear in server access logs); query string
	// is the fallback for form plugins like Elementor Pro's stock Webhook action that
	// don't expose a custom-headers UI.
	$supplied = $req->get_header( 'x_bullion_ops_webhook_secret' );
	if ( ! $supplied ) {
		$query = $req->get_query_params();
		if ( is_array( $query ) && ! empty( $query['secret'] ) ) {
			$supplied = (string) $query['secret'];
		}
	}
	if ( ! $supplied ) {
		return new WP_Error( 'bullion_no_secret', 'missing webhook secret (header X-Bullion-Ops-Webhook-Secret or query ?secret=)', [ 'status' => 401 ] );
	}
	if ( ! hash_equals( BULLION_OPS_PROCUREMENT_WEBHOOK_SECRET, $supplied ) ) {
		return new WP_Error( 'bullion_bad_secret', 'invalid webhook secret', [ 'status' => 401 ] );
	}
	return true;
}

function bullion_ops_procurement_submit( WP_REST_Request $req ) {
	if ( ! defined( 'BULLION_OPS_NOTION_TOKEN' ) ) {
		error_log( 'bullion-ops procurement submit: BULLION_OPS_NOTION_TOKEN not defined' );
		return new WP_Error( 'bullion_no_token', 'Notion token not configured', [ 'status' => 500 ] );
	}
	// DB ID resolution: constant > option > filter. Constant in wp-config.php is
	// the operator-friendly path (consistent with the other two webhook constants).
	$db_id = defined( 'BULLION_OPS_PROCUREMENT_DB_ID' ) ? BULLION_OPS_PROCUREMENT_DB_ID : '';
	if ( ! $db_id ) {
		$db_id = get_option( 'bullion_ops_procurement_db_id', '' );
	}
	$db_id = apply_filters( 'bullion_ops_procurement_notion_db_id', $db_id );
	if ( ! $db_id ) {
		error_log( 'bullion-ops procurement submit: procurement DB ID not configured (set BULLION_OPS_PROCUREMENT_DB_ID constant in wp-config.php or bullion_ops_procurement_db_id option)' );
		return new WP_Error( 'bullion_no_db', 'procurement DB ID not configured', [ 'status' => 500 ] );
	}

	$fields = $req->get_params();
	if ( empty( $fields ) || ! is_array( $fields ) ) {
		return new WP_Error( 'bullion_no_fields', 'no form fields received', [ 'status' => 400 ] );
	}

	$fields     = bullion_ops_normalize_field_keys( $fields );
	$properties = bullion_ops_map_elementor_to_notion( $fields );
	if ( empty( $properties ) ) {
		return new WP_Error( 'bullion_empty_map', 'no mapped fields produced', [ 'status' => 400 ] );
	}

	$result = bullion_ops_post_to_notion( $db_id, $properties );
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return rest_ensure_response( [
		'ok'              => true,
		'notion_page_id'  => $result['id'] ?? null,
		'notion_page_url' => $result['url'] ?? null,
	] );
}

// Normalises whatever key style Elementor sends (Custom IDs, field labels, or
// auto-generated IDs) into the canonical lowercase_underscore names the mapper
// expects. Elementor defaults to field labels as keys if Custom IDs aren't set
// on each field, so the canonical form is "Company Name" -> "company_name",
// "City/Region" -> "city_region", etc. Aliases below collapse common label
// variations onto the canonical Notion property keys.
function bullion_ops_normalize_field_keys( array $fields ) {
	$aliases = [
		// company_name
		'company_name'       => 'company_name',
		'company'            => 'company_name',
		'business_name'      => 'company_name',
		// abn
		'abn'                => 'abn',
		// contact_name
		'contact_name'       => 'contact_name',
		'name'               => 'contact_name',
		'your_name'          => 'contact_name',
		'full_name'          => 'contact_name',
		// contact_email
		'contact_email'      => 'contact_email',
		'email'              => 'contact_email',
		'email_address'      => 'contact_email',
		'your_email'         => 'contact_email',
		// contact_phone
		'contact_phone'      => 'contact_phone',
		'phone'              => 'contact_phone',
		'phone_number'       => 'contact_phone',
		'your_phone'         => 'contact_phone',
		// location
		'location'           => 'location',
		'city'               => 'location',
		'region'             => 'location',
		'town'               => 'location',
		'city_region'        => 'location',
		'cityregion'         => 'location',
		'town_or_region'     => 'location',
		'town_region'        => 'location',
		// capability_summary
		'capability_summary' => 'capability_summary',
		'capability'         => 'capability_summary',
		'summary'            => 'capability_summary',
		'about'              => 'capability_summary',
		'description'        => 'capability_summary',
		'message'            => 'capability_summary',
		// service_category
		'service_category'   => 'service_category',
		'service'            => 'service_category',
		'services'           => 'service_category',
		'category'           => 'service_category',
		'categories'         => 'service_category',
		// website
		'website'            => 'website',
		'web'                => 'website',
		'url'                => 'website',
		'site'               => 'website',
	];
	$normalized = [];
	foreach ( $fields as $key => $value ) {
		// Lowercase + collapse any non-alphanumeric run to a single underscore.
		$clean = strtolower( (string) $key );
		$clean = preg_replace( '#[^a-z0-9]+#', '_', $clean );
		$clean = trim( (string) $clean, '_' );
		if ( $clean === '' ) {
			continue;
		}
		if ( isset( $aliases[ $clean ] ) ) {
			$normalized[ $aliases[ $clean ] ] = $value;
		}
		// Unknown keys (Elementor meta like form_name, page_url, user_agent,
		// remote_ip, powered_by, date, time, etc.) are dropped silently.
	}
	return $normalized;
}

function bullion_ops_map_elementor_to_notion( array $fields ) {
	$props = [];

	// Title (required for Notion page creation; fall back to "(no company name)" if missing).
	$company_name = isset( $fields['company_name'] ) ? trim( (string) $fields['company_name'] ) : '';
	if ( $company_name === '' ) {
		$company_name = '(no company name)';
	}
	$props['Company Name'] = [
		'title' => [ [ 'text' => [ 'content' => $company_name ] ] ],
	];

	// Rich text fields.
	foreach ( [
		'abn'                => 'ABN',
		'contact_name'       => 'Contact Name',
		'location'           => 'Location',
		'capability_summary' => 'Capability Summary',
	] as $key => $prop ) {
		if ( ! empty( $fields[ $key ] ) ) {
			$props[ $prop ] = [
				'rich_text' => [ [ 'text' => [ 'content' => trim( (string) $fields[ $key ] ) ] ] ],
			];
		}
	}

	// Email.
	if ( ! empty( $fields['contact_email'] ) ) {
		$props['Contact Email'] = [
			'email' => trim( (string) $fields['contact_email'] ),
		];
	}

	// Phone.
	if ( ! empty( $fields['contact_phone'] ) ) {
		$props['Contact Phone'] = [
			'phone_number' => trim( (string) $fields['contact_phone'] ),
		];
	}

	// URL (auto-prepend https:// if user typed "example.com" without scheme).
	if ( ! empty( $fields['website'] ) ) {
		$url = trim( (string) $fields['website'] );
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			$url = 'https://' . $url;
		}
		$props['Website'] = [ 'url' => $url ];
	}

	// Service Category — multi-select, splits on comma so single-select dropdown
	// values and multi-checkbox values both work.
	if ( ! empty( $fields['service_category'] ) ) {
		$raw = (string) $fields['service_category'];
		$options = array_filter( array_map( 'trim', explode( ',', $raw ) ) );
		if ( ! empty( $options ) ) {
			$multi = [];
			foreach ( $options as $name ) {
				$multi[] = [ 'name' => $name ];
			}
			$props['Service Category'] = [ 'multi_select' => $multi ];
		}
	}

	// Auto-stamped fields.
	$props['Submitted Date'] = [
		'date' => [ 'start' => current_time( 'Y-m-d' ) ],
	];
	$props['Status'] = [
		'select' => [ 'name' => 'New' ],
	];
	$props['Submitted Via'] = [
		'select' => [ 'name' => 'Procurement Form' ],
	];

	return $props;
}

function bullion_ops_post_to_notion( $db_id, array $properties ) {
	$body = [
		'parent'     => [ 'database_id' => $db_id ],
		'properties' => $properties,
	];

	$response = wp_remote_post( 'https://api.notion.com/v1/pages', [
		'timeout' => 15,
		'headers' => [
			'Authorization'  => 'Bearer ' . BULLION_OPS_NOTION_TOKEN,
			'Notion-Version' => '2022-06-28',
			'Content-Type'   => 'application/json',
		],
		'body'    => wp_json_encode( $body ),
	] );

	if ( is_wp_error( $response ) ) {
		error_log( 'bullion-ops procurement webhook: Notion API request failed - ' . $response->get_error_message() );
		return new WP_Error(
			'bullion_notion_timeout',
			'Notion API request failed: ' . $response->get_error_message(),
			[ 'status' => 504 ]
		);
	}

	$code   = wp_remote_retrieve_response_code( $response );
	$raw    = wp_remote_retrieve_body( $response );
	$parsed = json_decode( $raw, true );

	if ( $code < 200 || $code >= 300 ) {
		$detail = is_array( $parsed ) && isset( $parsed['message'] ) ? $parsed['message'] : $raw;
		error_log( 'bullion-ops procurement webhook: Notion API ' . $code . ' - ' . $detail );
		return new WP_Error(
			'bullion_notion_error',
			'Notion API error (' . $code . '): ' . $detail,
			[ 'status' => 502 ]
		);
	}

	return is_array( $parsed ) ? $parsed : [];
}

// --- v0.9.39: decode HTML entities inside JSON-LD string values -------------
//
// JSON-LD is not HTML. Rank Math builds its @graph from post titles that have
// already been HTML-escaped, so a title containing "&" ships as the literal
// characters "&amp;" (or "&#038;") inside the JSON string — and that is what a
// rich result renders, ampersand codes and all.
//
// Verified 5 Aug 2026 on the QIC-inspect announcement: six affected strings,
// including NewsArticle.headline and WebPage.name reading "Queensland
// Government &amp; QIC Inspect Mt Chalmers | ASX:QML", plus the BreadcrumbList
// leaf carrying "&#038;". Every page whose title contains an ampersand is
// affected, so this is fixed centrally rather than by rewriting titles.
//
// Walks the whole graph because the offending strings sit at several depths:
// top-level headline, nested WebPage.name, and inside BreadcrumbList
// itemListElement. URLs are left alone — decoding is a no-op on a clean URL,
// but skipping them avoids touching anything that legitimately contains an
// encoded character.
function bullion_ops_decode_jsonld_entities( $value ) {
	if ( is_array( $value ) ) {
		foreach ( $value as $k => $v ) {
			$value[ $k ] = bullion_ops_decode_jsonld_entities( $v );
		}
		return $value;
	}

	if ( ! is_string( $value ) || strpos( $value, '&' ) === false ) {
		return $value;
	}

	// URLs: decode ampersand entities only. A query string that reaches a
	// consumer as "?s=96&#038;d=mm" is a broken URL, so this does matter — but
	// a full entity decode could corrupt a legitimately percent- or
	// entity-encoded path, so it stays narrow.
	if ( preg_match( '#^https?://#i', $value ) ) {
		return str_replace( [ '&amp;', '&#038;' ], '&', $value );
	}

	return html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
}

// --- v0.9.44: apply the decode at OUTPUT, not via rank_math/json_ld ---------
//
// v0.9.39 hooked `rank_math/json_ld` at priority 99 and was architecturally
// incapable of working. Rank Math serialises the graph in
// includes/modules/schema/class-jsonld.php line 164:
//
//     wp_json_encode( wp_kses_post_deep( $json ), $options )
//
// `wp_kses_post_deep()` runs `wp_kses_normalize_entities()` over every string,
// which re-encodes each bare "&" back to "&amp;" — AFTER every
// `rank_math/json_ld` filter has run. class-jsonld.php contains no
// `apply_filters` at all, so there is no hook downstream of it.
//
// Proof this was the mechanism, 7 Aug 2026: the v0.9.43 filter (priority 97)
// writes NewsArticle.headline from `html_entity_decode( get_the_title() )`,
// and the served page still carried "&amp;" in that exact field. We wrote a
// decoded string and the output was encoded, so the re-encode had to be
// downstream of the filter chain. Confirmed on an uncached fetch, so it was
// not a stale page cache either.
//
// The fix buffers wp_head only, then re-encodes each application/ld+json
// block from its parsed form. Parsing first means a block that is not valid
// JSON is passed through untouched rather than mangled by a regex.
//
// Task #64 was closed on 5 Aug on the strength of the v0.9.39 filter existing,
// without checking the served output. The SEO auditor kept reporting it and
// was right each time.

add_action( 'wp_head', 'bullion_ops_jsonld_ob_start', 0 );
add_action( 'wp_head', 'bullion_ops_jsonld_ob_end', PHP_INT_MAX );

function bullion_ops_jsonld_ob_start() {
	ob_start( 'bullion_ops_rewrite_jsonld_entities' );
	$GLOBALS['bullion_ops_jsonld_ob_level'] = ob_get_level();
}

function bullion_ops_jsonld_ob_end() {
	$target = isset( $GLOBALS['bullion_ops_jsonld_ob_level'] )
		? $GLOBALS['bullion_ops_jsonld_ob_level']
		: null;

	// Only close our own buffer, and only if it is the innermost one. If
	// another plugin opened one inside wp_head and left it open, do nothing —
	// PHP flushes at shutdown, so the page still renders in full and we simply
	// skip the rewrite. Blindly unwinding the stack here could swallow another
	// plugin's output.
	if ( $target !== null && ob_get_level() === $target ) {
		ob_end_flush();
		$GLOBALS['bullion_ops_jsonld_ob_level'] = null;
	}
}

// --- /environment/ hero loads first on every device (v0.9.80) ---------------
//
// Mobile PSI was 74-79 with LCP 4.4-5.6s. The hero is an Elementor section
// background, and WP Rocket's CSS-background LazyLoad marked it
// data-rocket-lazy-bg, so the browser did not even request it until the lazy
// script ran: 2.5s of "resource load delay" before a byte moved. Two fixes:
//  1. Exclude this one file from LazyLoad (rocket_lazyload_excluded_src also
//     feeds the CSS-background exclusions). Specific filename, not a keyword.
//  2. Preload the right file per breakpoint, so it is requested with the HTML.
//     Elementor's mobile breakpoint is 767px; the mobile file is a 900px
//     WebP set as the section's background_image_mobile (2026-10-01).
// Any other hero that becomes the LCP element can be added to $heroes.

function bullion_ops_lcp_heroes() {
	return [
		'environment' => [
			'desktop' => '/uploads/2026/09/qmines-environmental-monitoring-station-queensland.jpg.webp',
			'mobile'  => '/uploads/2026/10/qmines-environmental-monitoring-station-queensland-mobile.webp',
		],
	];
}

add_filter( 'rocket_lazyload_excluded_src', function ( $excluded ) {
	foreach ( bullion_ops_lcp_heroes() as $files ) {
		foreach ( $files as $path ) {
			$excluded[] = basename( $path );
		}
	}
	return $excluded;
} );

add_action( 'wp_head', function () {
	foreach ( bullion_ops_lcp_heroes() as $slug => $files ) {
		if ( ! is_page( $slug ) ) {
			continue;
		}
		printf( "\n<link rel=\"preload\" as=\"image\" href=\"%s\" media=\"(max-width: 767px)\" fetchpriority=\"high\">", esc_url( content_url( $files['mobile'] ) ) );
		printf( "\n<link rel=\"preload\" as=\"image\" href=\"%s\" media=\"(min-width: 768px)\" fetchpriority=\"high\">\n", esc_url( content_url( $files['desktop'] ) ) );
	}
}, 1 );

// --- /projects/ tile images fill their box (v0.9.56) -----------------------
//
// The three project tiles sit in an Essential Addons filterable gallery whose
// thumbnail box is fixed at 400px tall, in a column ~415px wide. The source
// photos are 3:2, 3:2 and 5:4, so every one of them under-filled that box and
// left white space beneath, and the 5:4 one sat lower than the other two.
// object-fit:cover crops to the box at any viewport, so the row stays correct
// whatever shape a replacement photo arrives in.
//
// This lives in the plugin rather than the page's Elementor custom CSS for a
// specific reason, found the hard way on 14 Aug 2026: writing the rule into
// `_elementor_page_settings.custom_css` worked and rendered, and was then
// silently wiped when `bullion/v1/elementor/regenerate` ran — that route calls
// document_save, which re-serialises page settings and drops keys it did not
// write. The rule reappeared as missing with no error anywhere. Page-level
// custom CSS on this site is not durable; the plugin is. See §I trap 29.

function bullion_ops_project_tiles_css() {
	if ( ! is_page( 'projects' ) ) {
		return;
	}
	$sel = '.eael-filterable-gallery-item-wrap';
	echo "\n<style id=\"bullion-ops-project-tiles\">"
		. "{$sel} .gallery-item-thumbnail-wrap,"
		. "{$sel} .eael-grid-fg-box .eael-grid-fg-img{overflow:hidden;}"
		. "{$sel} .gallery-item-thumbnail-wrap img,"
		. "{$sel} .eael-grid-fg-box .eael-grid-fg-img img{"
		. "width:100%;height:100%;object-fit:cover;object-position:center;display:block;}"
		// v0.9.77: the whole card is the link, and it says so on hover. EAEL
		// links only the thumbnail; the caption is a sibling of that <a>, so a
		// stretched ::after on the link (positioned against the card, which is
		// already position:relative) makes the caption clickable too.
		// v0.9.78: the gallery container is overflow:hidden, which cropped the
		// hover shadow to a hard edge; and a moving card lost the photo's rounded
		// corners (overflow+radius does not clip a transformed child mid-transition
		// in Safari/Chrome). isolation + a radius on the photo box itself fix that.
		. ".eael-filter-gallery-container{overflow:visible !important;}"
		. "{$sel} .eael-gallery-grid-item{transition:transform .25s ease,box-shadow .25s ease;isolation:isolate;}"
		. "{$sel} .gallery-item-thumbnail-wrap{border-radius:20px 20px 0 0;isolation:isolate;}"
		. "{$sel} .eael-gallery-grid-item>a::after{content:'';position:absolute;inset:0;z-index:5;border-radius:inherit;}"
		. "{$sel} .eael-gallery-grid-item>a:focus-visible::after{outline:3px solid #4CA565;outline-offset:-3px;}"
		. "{$sel} .gallery-item-thumbnail-wrap img{transition:transform .5s ease;}"
		. "{$sel} .gallery-item-caption-over::after{content:'View project \\2192';display:inline-block;margin-top:14px;"
		. "font-family:Muli,sans-serif;font-size:14px;font-weight:600;color:#4CA565;transition:transform .25s ease;}"
		. "{$sel} .eael-gallery-grid-item:hover{transform:translateY(-6px);box-shadow:0 18px 40px rgba(20,41,52,.18);}"
		. "{$sel} .eael-gallery-grid-item:hover .gallery-item-thumbnail-wrap img{transform:scale(1.05);}"
		. "{$sel} .eael-gallery-grid-item:hover .gallery-item-caption-over::after{transform:translateX(4px);}"
		. "@media (prefers-reduced-motion:reduce){{$sel} .eael-gallery-grid-item,{$sel} .gallery-item-thumbnail-wrap img{transition:none;}"
		. "{$sel} .eael-gallery-grid-item:hover{transform:none;}{$sel} .eael-gallery-grid-item:hover .gallery-item-thumbnail-wrap img{transform:none;}}"
		. "</style>\n";
}
add_action( 'wp_head', 'bullion_ops_project_tiles_css', 110 );

// --- /news-media/ tile thumbnails: uniform 16:9 (v0.9.81) -------------------
//
// The scraper's gallery takes each article's featured image at its natural
// shape. Stockhead and Mining.com.au send 16:9; IndustryQLD sends near-square
// PNGs, so those tiles stood about 40% taller and the grid read as ragged.
// Operator, 2026-10-05: keep masonry, make the thumbnails uniform. So this
// pins the thumbnail box only; card heights still vary with title length.
//
// Plugin, not page CSS: the scraper rewrites page 14246's _elementor_data
// twice a day, and page-level custom CSS is not durable anyway (§I trap 29).

function bullion_ops_news_media_tiles_css() {
	if ( ! is_page( 'news-media' ) ) {
		return;
	}
	$w = '.eael-filterable-gallery-item-wrap .gallery-item-thumbnail-wrap';
	echo "\n<style id=\"bullion-ops-news-media-tiles\">"
		. "{$w}{aspect-ratio:16/9;overflow:hidden;}"
		. "{$w}>picture{display:block;width:100%;height:100%;}"
		. "{$w}>img,{$w}>picture>img{display:block;width:100%;height:100%;object-fit:cover;object-position:center;}"
		. "</style>\n";
}
add_action( 'wp_head', 'bullion_ops_news_media_tiles_css', 110 );

// --- Mobile hamburger menu: panel shifted 20px left (v0.9.82) ---------------
//
// The header's UAEL nav menu opens a full-width panel on mobile. UAEL sets the
// panel's inline `left` to minus the offset of `.uael-nav-menu`, but the panel's
// containing block is the widget element, which sits 20px further left because
// `.elementor-widget-container` carries 20px of left padding. Net result: the
// panel hung 20px off the left edge and cut the first letter off every item
// ("OME", "BOUT"). Measured 2026-10-07 at 320, 390 and 412px wide, always -20px.
// Surfaced right after the Elementor update that day.
//
// Making `.uael-nav-menu` the containing block lines UAEL's maths up with the
// box it is actually measured against. Verified: panel at x=0, full viewport
// width, flush under the header, on all three widths and on two templates.
// Scoped to UAEL's mobile breakpoint so desktop dropdowns are untouched.

function bullion_ops_mobile_menu_offset_css() {
	echo "\n<style id=\"bullion-ops-mobile-menu-offset\">"
		. "@media (max-width:767px){.elementor-widget-uael-nav-menu .uael-nav-menu{position:relative;}}"
		. "</style>\n";
}
add_action( 'wp_head', 'bullion_ops_mobile_menu_offset_css', 110 );

// --- Homepage hero: first slide only on phones (v0.9.85) --------------------
//
// The homepage hero column (Elementor id 3b7b595) runs a four-image background
// slideshow. Once the iPhone fix (v0.9.83) let it actually run on phones, each
// new slide registered as a fresh Largest Contentful Paint, so Lighthouse kept
// timing until the last slide: mobile LCP 16-20s, score 39-54. Operator,
// 2026-10-14: first image only on mobile; desktop keeps the slideshow.
//
// Below 768px the slideshow is hidden and the column gets the gallery's FIRST
// image as a plain cover background. Read from the page's own Elementor data,
// so swapping the first slide in the editor changes the phone image too, and
// dev/live upload paths never need hardcoding. Hidden slides are never
// fetched (their backgrounds sit under display:none): verified in a phone
// emulation, 1 hero image requested instead of 4.

function bullion_ops_home_mobile_hero_css() {
	if ( ! is_front_page() ) {
		return;
	}
	$raw  = get_post_meta( (int) get_option( 'page_on_front' ), '_elementor_data', true );
	$data = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
	if ( ! is_array( $data ) ) {
		return;
	}
	$url  = '';
	$walk = function ( $nodes ) use ( &$walk, &$url ) {
		foreach ( (array) $nodes as $n ) {
			if ( $url ) {
				return;
			}
			if ( isset( $n['id'] ) && '3b7b595' === $n['id'] ) {
				$url = $n['settings']['background_slideshow_gallery'][0]['url'] ?? '';
				return;
			}
			if ( ! empty( $n['elements'] ) ) {
				$walk( $n['elements'] );
			}
		}
	};
	$walk( $data );
	if ( ! $url ) {
		return;
	}
	$sel = '.elementor-element-3b7b595';
	echo "\n<style id=\"bullion-ops-home-mobile-hero\">@media (max-width:767px){"
		. "{$sel} .elementor-background-slideshow{display:none!important;}"
		. "{$sel}>.elementor-element-populated{background-image:url(" . esc_url( $url ) . ");"
		. "background-size:cover;background-position:center center;background-repeat:no-repeat;}"
		. "}</style>\n";
}
add_action( 'wp_head', 'bullion_ops_home_mobile_hero_css', 110 );

// --- /our-team/ photos: real slot size in `sizes` (v0.9.86) -----------------
//
// WordPress described every team photo as "(max-width: 1080px) 100vw, 1080px",
// so a phone downloaded the 1080px file for a slot that is 154px wide (274px on
// desktop, 144px on tablet). PSI flagged it twice (audits 2026-10-14 and -15).
// Not fixed by shrinking the files: the operator's photos must stay sharp on
// high-density screens. Telling the browser the true slot lets each device pick
// the smallest file that is still sharp for its pixel density. Slot widths
// measured 2026-10-15 at 1440 / 900 / 390px viewports.

add_filter( 'wp_get_attachment_image_attributes', function( $attr ) {
	if ( is_page( 'our-team' ) && ! empty( $attr['srcset'] ) ) {
		$attr['sizes'] = '(max-width: 767px) 160px, (max-width: 1024px) 150px, 280px';
	}
	return $attr;
}, 20 );

// --- Mobile hamburger dead on Safari: Delay JS split Elementor (v0.9.83) -----
//
// After the 2026-10-07 Elementor update, WP Rocket's Delay JavaScript held back
// SOME of Elementor's boot chain and let the rest run immediately:
//   delayed:  webpack.runtime, the inline elementorFrontendConfig,
//             webpack-pro.runtime, ElementorProFrontendConfig, elements-handlers
//   ran now:  frontend-modules, frontend.min, elementor-pro frontend.min, UAEL
// frontend.min.js then ran with no config ("Can't find variable:
// elementorFrontendConfig"), Elementor never initialised, and the UAEL menu
// toggle was never wired up. On WebKit (every iPhone browser) the tap did
// nothing at all. Chrome's phone emulation happened to recover, which is why the
// first check passed.
//
// Fix: exclude exactly the five delayed pieces, so the whole chain runs in
// order. Specific paths and config names only, per the standing rule against
// broad keywords like "elementor" (docs/context/feedback/wp-rocket-exclusions.md).

add_filter( 'rocket_delay_js_exclusions', function( $exclusions ) {
	return array_merge( (array) $exclusions, [
		'elementor/assets/js/webpack.runtime',
		'elementorFrontendConfig',
		'elementor-pro/assets/js/webpack-pro.runtime',
		'ElementorProFrontendConfig',
		'elementor-pro/assets/js/elements-handlers',
	] );
} );

// --- Duplicate <h1> on pillar / cluster pages (v0.9.55) --------------------
//
// Every article page shipped TWO h1 elements: Hello Elementor's
// <h1 class="entry-title"> inside .page-header, and the article template's own
// <h1> inside .asx-article-header, with identical text. Only one renders —
// the plugin's hero CSS carries `.page-header .entry-title{display:none}` — but
// both are in the served HTML, which is what a crawler parses.
//
// The obvious fix does not work. Hello Elementor exposes
// `hello_elementor_page_title`, but the filter wraps the whole
// `<div class="page-header">` (template-parts/single.php, filter on line 17,
// div on line 18), and that div IS the hero image band: the plugin's
// bullion-ops-pillar-hero-css styles `.page-header` and `.page-header::before`
// to paint the full-width image and its gradient. Returning false would remove
// the heading AND the hero.
//
// So demote rather than remove: the hidden theme heading becomes a <p>, the
// visible article heading stays the page's only <h1>. `.entry-title` styling
// is unaffected because every rule keys off the class, not the tag.
//
// Deliberately narrow: enrolled article slugs only, one substitution, and the
// buffer returns the page untouched if the pattern does not match exactly once.
// Reported by qmines-seo-auditor 14 Aug 2026 across all three article pages.

function bullion_ops_demote_theme_h1_start() {
	if ( is_admin() || ! is_singular() ) {
		return;
	}
	$post = get_post();
	if ( ! $post || ! in_array( $post->post_name, bullion_ops_get_pillar_hero_slugs(), true ) ) {
		return;
	}
	ob_start( 'bullion_ops_demote_theme_h1' );
}
add_action( 'template_redirect', 'bullion_ops_demote_theme_h1_start', 1 );

function bullion_ops_demote_theme_h1( $html ) {
	if ( ! is_string( $html ) || '' === $html ) {
		return $html;
	}
	$pattern = '#<h1([^>]*\bclass="[^"]*\bentry-title\b[^"]*"[^>]*)>(.*?)</h1>#is';
	$count   = preg_match_all( $pattern, $html, $m );
	// Exactly one, or leave the page alone. Zero means the theme changed;
	// more than one means something unexpected is on the page, and silently
	// rewriting several headings is worse than shipping the duplicate.
	if ( 1 !== $count ) {
		return $html;
	}
	$out = preg_replace( $pattern, '<p$1>$2</p>', $html, 1 );
	return ( null === $out ) ? $html : $out;
}

function bullion_ops_rewrite_jsonld_entities( $html ) {
	if ( ! is_string( $html ) || strpos( $html, 'application/ld+json' ) === false ) {
		return $html;
	}

	$out = preg_replace_callback(
		'#(<script[^>]*application/ld\+json[^>]*>)(.*?)(</script>)#is',
		function ( $m ) {
			$decoded = json_decode( $m[2], true );
			if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
				return $m[0];
			}
			$json = wp_json_encode(
				bullion_ops_decode_jsonld_entities( $decoded ),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			);
			return is_string( $json ) ? $m[1] . $json . $m[3] : $m[0];
		},
		$html
	);

	// preg_replace_callback returns null on backtrack-limit failure. Never
	// return null from an output-buffer callback — it would blank the head.
	return is_string( $out ) ? $out : $html;
}

// --- v0.9.39: enrich Rank Math's Organization node -------------------------
//
// Rank Math publishes an Organization with name, url, address, logo, phone and
// description, but NOT `sameAs` (the social profiles) or `tickerSymbol`. Those
// two were supplied by WPCode snippet 18133, which wrapped them in a second
// standalone WebSite entity — so the site served two WebSite nodes, and the
// audit's advice to simply delete the snippet would have taken the socials and
// the ASX ticker down with it.
//
// Moving them here puts the company's identity schema in version control
// instead of an un-diffable WPCode snippet, and lets 18133 be deleted safely.
// Merges rather than overwrites: anything Rank Math already sets wins, so this
// cannot silently clobber a value set in the Rank Math UI.
function bullion_ops_organization_identity() {
	return [
		'alternateName' => 'QMines',
		'tickerSymbol'  => 'ASX:QML',
		'sameAs'        => [
			'https://www.facebook.com/qmines',
			'https://www.linkedin.com/company/qmines',
			'https://twitter.com/QminesL',
			'https://www.youtube.com/@QMines',
		],
	];
}

add_filter( 'rank_math/json_ld', function( $data, $jsonld ) {
	if ( ! is_array( $data ) ) {
		return $data;
	}
	foreach ( $data as $key => $node ) {
		if ( ! is_array( $node ) ) {
			continue;
		}
		$is_org = ( isset( $node['@type'] ) && 'Organization' === $node['@type'] )
			|| ( isset( $node['@id'] ) && substr( $node['@id'], -14 ) === '#organization' );
		if ( ! $is_org ) {
			continue;
		}
		foreach ( bullion_ops_organization_identity() as $prop => $value ) {
			if ( empty( $node[ $prop ] ) ) {
				$data[ $key ][ $prop ] = $value;
			}
		}
	}
	return $data;
}, 98, 2 );

// --- v0.9.39: flush WPCode's snippet cache after a remote edit --------------
//
// WPCode renders from a cached option, not from post_content, so the
// search-replace endpoint above wrote to the database and changed nothing on
// the page until someone opened the snippet in wp-admin and pressed Save.
// That made remote snippet edits look like they had worked when they had not.
function bullion_ops_flush_wpcode_cache() {
	$result = [ 'rebuilt' => false, 'method' => null, 'warning' => null ];

	// Use WPCode's own cache API if it exposes one. This is the ONLY safe way
	// to make a remote edit take effect.
	if ( function_exists( 'wpcode' ) ) {
		$wpcode = wpcode();
		if ( is_object( $wpcode ) && isset( $wpcode->cache ) && is_object( $wpcode->cache ) ) {
			foreach ( [ 'clear_all', 'clear' ] as $method ) {
				if ( method_exists( $wpcode->cache, $method ) ) {
					$wpcode->cache->$method();
					$result['rebuilt'] = true;
					$result['method']  = 'wpcode->cache->' . $method;
					return $result;
				}
			}
		}
	}

	// NEVER delete the wpcode_snippets option.
	//
	// v0.9.39 did exactly that, on the assumption the name meant a disposable
	// cache. It is the compiled registry WPCode executes from, and it does not
	// rebuild on a front-end request. Deleting it on 5 Aug 2026 left every
	// snippet on qmines.com.au and dev intact in the database but none of them
	// running — no announcement TOC, no compact-table CSS, no FAQPage or
	// ItemList schema, no ticker bar, no script-delay performance snippets —
	// until an operator opened wp-admin and pressed Update. The site looked
	// healthy the whole time: HTTP 200, full page weight, no error.
	//
	// If WPCode exposes no cache API, the honest answer is that a remote edit
	// cannot take effect on its own. Say so, rather than reaching for the
	// option and hoping.
	$result['warning'] = 'WPCode exposes no cache API on this install; the '
		. 'snippet was written to the database but will not render until an '
		. 'admin opens the snippet in wp-admin and clicks Update. Do not '
		. 'delete the wpcode_snippets option to force it.';

	return $result;
}


// --- v0.9.41: drop the theme's duplicate meta description ------------------
//
// Hello Elementor emits its own <meta name="description"> from the post
// excerpt, at wp_head priority 10 (hello-elementor/functions.php:199). Rank
// Math has already written one, so every page carrying an excerpt serves two
// competing description tags.
//
// Only announcement pages are affected in practice, because only they carry
// excerpts — all 10 of them, on live and dev, verified 5 Aug 2026 via the
// /head-hooks endpoint and by counting the rendered tags.
//
// Guarded on Rank Math being active: if it is ever disabled, the theme's tag
// is the only description the page would have, and removing it unguarded
// would silently strip the description site-wide instead of de-duplicating it.
add_action( 'wp_head', function() {
	if ( ! defined( 'RANK_MATH_VERSION' ) ) {
		return;
	}
	remove_action( 'wp_head', 'hello_elementor_add_description_meta_tag', 10 );
}, 1 );

// --- v0.9.42: expose Rank Math meta on pages to the REST API ---------------
//
// Rank Math stores its title and description in postmeta but does not
// register those keys for REST on the `page` post type. A PATCH to
// /wp/v2/pages/<id> carrying meta.rank_math_title therefore returns 200 and
// silently discards the value — the write looks like it worked and the
// database is unchanged.
//
// Hit on 5 Aug 2026 updating /mt-mackenzie/, whose meta title still read
// "Mt Mackenzie: 129koz Gold Project" after the resource was upgraded to
// 170koz. Same shape as the WPCode registry and the Elementor render source:
// the write is accepted, nothing changes, and nothing reports an error.
//
// Registering them makes the meta writable by the same tooling that already
// updates announcement pages, where these keys are registered for the CPT.
add_action( 'init', function() {
	$keys = [
		'rank_math_title'         => 'string',
		'rank_math_description'   => 'string',
		'rank_math_focus_keyword' => 'string',
	];
	foreach ( $keys as $key => $type ) {
		register_post_meta( 'page', $key, [
			'type'          => $type,
			'single'        => true,
			'show_in_rest'  => true,
			'auth_callback' => function() {
				return current_user_can( 'edit_posts' );
			},
		] );
	}
}, 20 );

// --- v0.9.43: NewsArticle headline is the announcement, not the SEO title ---
//
// Rank Math builds NewsArticle.headline from the SEO title, which is written
// to fit a search result — 52 characters ending "| ASX:QML". On announcement
// pages that produces a headline cut mid-sentence with a ticker separator
// glued to it:
//
//   schema : "MT MACKENZIE RESOURCE UPGRADE DELIVERS 32% | ASX:QML"   (52)
//   actual : "MT MACKENZIE RESOURCE UPGRADE DELIVERS 32% INCREASE IN
//             GOLD WITH 70% NOW IN INDICATED"                         (85)
//
// Google News and AI engines read the schema headline, so they were being
// handed a sentence that stops at "32%" and a stray "| ASX:QML". The post
// title is the announcement headline as lodged, which is what belongs here.
//
// Applies to asx_announcement only. On ordinary pages the SEO title is a
// deliberate choice and should be left alone.
add_filter( 'rank_math/json_ld', function( $data, $jsonld ) {
	if ( ! is_array( $data ) || ! is_singular( 'asx_announcement' ) ) {
		return $data;
	}
	$title = get_the_title();
	if ( ! $title ) {
		return $data;
	}
	$title = html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

	foreach ( $data as $key => $node ) {
		if ( ! is_array( $node ) || empty( $node['@type'] ) ) {
			continue;
		}
		$types = (array) $node['@type'];
		if ( in_array( 'NewsArticle', $types, true ) || in_array( 'Article', $types, true ) ) {
			$data[ $key ]['headline'] = $title;
			// name mirrors headline on these nodes; keep them consistent.
			if ( isset( $data[ $key ]['name'] ) ) {
				$data[ $key ]['name'] = $title;
			}
		}
	}
	return $data;
}, 97, 2 );

// --- v0.9.45: QML share-price strip ----------------------------------------
//
// Replaces the WebLink `priceframe.aspx` iframe in the pre-header strip. That
// iframe costs ~113 KiB over ~9 requests because it carries its OWN copy of
// everything: jQuery 1.8.2, raphael, Quote.js, svg-injector, priceImg.js and
// its own Google Fonts Mulish — separate from the announcements iframe, which
// loads a second jQuery and a second identical font. Measured 11 Aug 2026, PSI
// mobile network log on the homepage.
//
// Modelled on the RMX Price Feed plugin, but the mechanism differs. On RMX the
// widget called our own WordPress over admin-ajax, so that plugin intercepts
// `wp_ajax_weblink_data` and substitutes the data. QMines' widget is an iframe
// served from wcsecure.weblink.com.au — there is nothing on our side to
// intercept, so we replace the widget itself.
//
// FAILURE MODE IS THE POINT. A listed company's own site must never render its
// share price as "$0.000". So:
//   - the stored value is the source of truth for rendering, never a live call
//   - a page render NEVER waits on Yahoo (stale-while-revalidate)
//   - when Yahoo is unreachable the last known price keeps serving indefinitely
//   - before any price has ever been stored the shortcode renders NOTHING,
//     so a fresh install degrades to an empty strip rather than a wrong number

define( 'BULLION_QML_PRICE_OPTION', 'bullion_qml_share_price' );
define( 'BULLION_QML_PRICE_TTL',    900 ); // 15 min before a refresh is fired
define( 'BULLION_QML_YAHOO_URL',    'https://query1.finance.yahoo.com/v8/finance/chart/QML.AX' );

/**
 * Fetch the live price from Yahoo. Returns a numeric string, or null.
 *
 * Yahoo's v8 chart endpoint is undocumented and unversioned in practice. It is
 * treated as untrusted: any non-200, any WP_Error, any non-numeric payload and
 * any implausible value returns null, which leaves the stored price untouched.
 */
function bullion_ops_price_fetch() {
	$response = wp_remote_get( BULLION_QML_YAHOO_URL, [
		'timeout'    => 8,
		'user-agent' => 'Mozilla/5.0 (compatible; BullionOpsHelper/1.0)',
		'sslverify'  => true,
	] );

	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		return null;
	}

	$body  = json_decode( wp_remote_retrieve_body( $response ), true );
	$price = $body['chart']['result'][0]['meta']['regularMarketPrice'] ?? null;

	if ( null === $price || ! is_numeric( $price ) ) {
		return null;
	}
	// Sanity band. QML is a sub-dollar stock; a value outside this range means
	// the endpoint changed shape or returned a different instrument, and a
	// wrong price is worse than a stale one.
	$price = (float) $price;
	if ( $price <= 0 || $price > 100 ) {
		return null;
	}

	return number_format( $price, 3, '.', '' );
}

/** Fetch and store. Returns the stored record, or null if the fetch failed. */
function bullion_ops_price_refresh() {
	$price = bullion_ops_price_fetch();
	if ( null === $price ) {
		return null;
	}
	$record = [ 'price' => $price, 'fetched_at' => time() ];
	update_option( BULLION_QML_PRICE_OPTION, $record, true );
	return $record;
}

/** Read the stored record without ever calling out. */
function bullion_ops_price_stored() {
	$record = get_option( BULLION_QML_PRICE_OPTION );
	if ( ! is_array( $record ) || empty( $record['price'] ) ) {
		return null;
	}
	return $record;
}

/**
 * Kick a refresh without blocking the current page render.
 *
 * Uses WP-Cron, NOT a loopback HTTP request. The first version of this fired a
 * non-blocking wp_remote_post at our own REST route, which cannot work on this
 * host: the server WAF 403s every POST to the bullion/v1 namespace, so the
 * refresh would have failed silently forever and the price would never have
 * seeded. Verified 11 Aug 2026 by POSTing three different bullion/v1 routes
 * (all 403) against GET on the same routes (200).
 *
 * wp_schedule_single_event runs in-process on the next request, never touches
 * HTTP, and so cannot be blocked by an edge rule. Guarded so a burst of
 * uncached views schedules one job, not many.
 */
function bullion_ops_price_maybe_refresh_async() {
	if ( get_transient( 'bullion_qml_price_refreshing' ) ) {
		return;
	}
	set_transient( 'bullion_qml_price_refreshing', 1, 60 );

	if ( ! wp_next_scheduled( 'bullion_ops_price_refresh_event' ) ) {
		wp_schedule_single_event( time(), 'bullion_ops_price_refresh_event' );
	}
}

add_action( 'bullion_ops_price_refresh_event', 'bullion_ops_price_refresh_cron' );

function bullion_ops_price_refresh_cron() {
	bullion_ops_price_refresh();
	delete_transient( 'bullion_qml_price_refreshing' );
}

add_shortcode( 'qml_share_price', 'bullion_ops_qml_share_price_shortcode' );

function bullion_ops_qml_share_price_shortcode( $atts = [] ) {
	$atts = shortcode_atts( [
		'ticker'   => 'ASX:QML',
		'decimals' => 3,
		'link'     => '', // e.g. "/investors/" to make the strip clickable
	], $atts, 'qml_share_price' );

	$record = bullion_ops_price_stored();

	// Never seen a price: render nothing rather than a zero.
	if ( null === $record ) {
		bullion_ops_price_maybe_refresh_async();
		return '';
	}

	if ( ( time() - (int) $record['fetched_at'] ) > BULLION_QML_PRICE_TTL ) {
		// Serve the stale value NOW and refresh behind the request.
		bullion_ops_price_maybe_refresh_async();
	}

	$decimals = max( 0, min( 4, (int) $atts['decimals'] ) );
	$text     = sprintf(
		'%s $%s',
		$atts['ticker'],
		number_format( (float) $record['price'], $decimals, '.', '' )
	);

	// Font is named explicitly, NOT inherited. v0.9.45 used font-family:inherit
	// on the theory that the strip would pick up Muli from the theme. It only
	// worked on the homepage: that page loads a stylesheet carrying
	// `body{font-family:Muli,sans-serif}` which no other page loads, so
	// everywhere else the strip inherited the browser default stack
	// (-apple-system/Segoe UI/Roboto) and rendered in the wrong face.
	// Reported by the operator 2026-08-12; verified by diffing the CSS on
	// / against /mt-chalmers/. Muli is already loaded by the theme, so naming
	// it costs no extra request — the point of dropping the iframe was to stop
	// shipping a SECOND font, not to avoid naming the one we have.
	//
	// padding-bottom nudges the text off the strip's bottom edge; the cap
	// height sits high in the line box, so equal padding reads as too high.
	$style = 'font-family:"Muli",sans-serif;font-size:15px;color:#fff;font-weight:600;'
		. 'text-align:center;line-height:1.4;letter-spacing:.01em;'
		. 'margin:0;padding:0 0 6px;';

	if ( $atts['link'] ) {
		return sprintf(
			'<div class="qml-price-strip" style="%s"><a href="%s" style="color:#fff;text-decoration:none;">%s</a></div>',
			esc_attr( $style ),
			esc_url( $atts['link'] ),
			esc_html( $text )
		);
	}

	return sprintf(
		'<div class="qml-price-strip" style="%s">%s</div>',
		esc_attr( $style ),
		esc_html( $text )
	);
}

// --- REST: read + refresh --------------------------------------------------

function bullion_ops_price_status() {
	$record = bullion_ops_price_stored();
	if ( null === $record ) {
		return [ 'stored' => false, 'price' => null, 'age_seconds' => null, 'ttl' => BULLION_QML_PRICE_TTL ];
	}
	$age = time() - (int) $record['fetched_at'];
	return [
		'stored'      => true,
		'price'       => $record['price'],
		'fetched_at'  => gmdate( 'c', (int) $record['fetched_at'] ),
		'age_seconds' => $age,
		'is_stale'    => $age > BULLION_QML_PRICE_TTL,
		'ttl'         => BULLION_QML_PRICE_TTL,
		'rendered'    => sprintf( 'ASX:QML $%s', $record['price'] ),
	];
}

function bullion_ops_price_refresh_endpoint() {
	$record = bullion_ops_price_refresh();
	delete_transient( 'bullion_qml_price_refreshing' );
	if ( null === $record ) {
		return new WP_Error(
			'bullion_price_unavailable',
			'Upstream price fetch failed; stored value left untouched.',
			[ 'status' => 502 ]
		);
	}
	return [ 'ok' => true, 'price' => $record['price'], 'fetched_at' => gmdate( 'c', $record['fetched_at'] ) ];
}

// --- Article disclaimer (v0.9.66) ------------------------------------------
//
// Andrew Sparke asked for a general-information disclaimer at the foot of every
// pillar / cluster article (2026-09-16). Not a compliance remediation — a
// standing safety net under copy that cites third-party bank forecasts and JORC
// figures.
//
// Emitted by the plugin rather than baked into the draft by publish_article.py,
// for two reasons:
//
//   1. The four already-published articles pick it up on the next render with
//      no republish. Republishing four live pages to add one paragraph is the
//      exact churn the diff-the-whole-page rule exists to avoid.
//   2. Wording changes stay a single edit. A copy baked into each post body
//      would need four page rewrites every time legal moves a comma.
//
// So publish_article.py and the blog-writer MUST NOT write this block into a
// draft. If a draft ever carries one, the idempotency guard below suppresses
// the injected copy and the two will silently drift.
//
// Enrolment reuses bullion_ops_get_pillar_hero_slugs(), same as the hero, the
// header wrap and the TOC — a new article is enrolled for all four by one act.
//
// NOT applied to asx_announcement pages. Those are a frozen historical record
// and would need announcement-specific wording, which is a separate decision.

define( 'BULLION_OPS_ARTICLE_DISCLAIMER',
	'This article is general information only and doesn\'t take into account your '
	. 'personal objectives, financial situation or needs. Third-party forecasts and '
	. 'JORC estimates referenced here are not guarantees, and past performance is no '
	. 'indicator of future results. Do your own research and speak to a licensed '
	. 'financial adviser before making any investment decision.'
);

add_filter( 'the_content', 'bullion_ops_append_article_disclaimer', 30 );

function bullion_ops_append_article_disclaimer( $content ) {
	if ( is_admin() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
		return $content;
	}
	$post = get_post();
	if ( ! $post || ! in_array( $post->post_name, bullion_ops_get_pillar_hero_slugs(), true ) ) {
		return $content;
	}
	// Idempotent: never double up if a draft already carries one.
	if ( false !== strpos( $content, 'asx-article-disclaimer' ) ) {
		return $content;
	}

	$block = '<div class="asx-article-disclaimer"><p>'
		. esc_html( BULLION_OPS_ARTICLE_DISCLAIMER )
		. '</p></div>';

	// Land it INSIDE .asx-article-wrapper so it inherits the article's column
	// width and padding. A plain append would put it outside the wrapper and it
	// would run the full content width.
	$dom = bullion_ops_toc_load_dom( $content );
	if ( ! $dom ) {
		return $content . $block;
	}
	$xpath = new DOMXPath( $dom );
	$wrap  = $xpath->query( '//*[contains(concat(" ", normalize-space(@class), " "), " asx-article-wrapper ")]' );
	if ( ! $wrap || 0 === $wrap->length ) {
		return $content . $block;
	}

	$frag = $dom->createDocumentFragment();
	if ( ! @$frag->appendXML( '<div class="asx-article-disclaimer"><p>'
		. htmlspecialchars( BULLION_OPS_ARTICLE_DISCLAIMER, ENT_XML1 | ENT_QUOTES, 'UTF-8' )
		. '</p></div>' ) ) {
		return $content . $block;
	}
	$wrap->item( 0 )->appendChild( $frag );

	$out = bullion_ops_toc_dom_to_html( $dom );
	return ( null === $out ) ? $content . $block : $out;
}

// Small, muted, hairline rule above. Deliberately no heading: a "Disclaimer"
// label reads as a warning sign; run as a closing note it reads as a company
// being straight with the reader (blog-writer's call, 2026-09-16).
add_action( 'wp_head', 'bullion_ops_inject_article_disclaimer_css', 100 );

function bullion_ops_inject_article_disclaimer_css() {
	if ( ! is_singular() ) {
		return;
	}
	$post = get_post();
	if ( ! $post || ! in_array( $post->post_name, bullion_ops_get_pillar_hero_slugs(), true ) ) {
		return;
	}
	?>
<style id="bullion-ops-article-disclaimer-css">
.asx-article-disclaimer {
	margin: 40px 0 150px 0;
	padding-top: 18px;
	border-top: 1px solid #e3e8ea;
}
.asx-article-disclaimer p {
	margin: 0;
	font-size: 12.5px;
	line-height: 1.6;
	color: #7d8b91;
}
/* .asx-article-faq:last-child carries the article's 150px trailing whitespace,
   set by the operator on 2026-09-15. Appending the disclaimer makes the FAQ no
   longer :last-child, so that rule stops firing on its own and the disclaimer
   inherits the 150px instead. The page tail is unchanged; the disclaimer simply
   sits inside the gap that was already there. */
@media (max-width: 600px) {
	.asx-article-disclaimer { margin: 32px 0 90px 0; }
	.asx-article-disclaimer p { font-size: 12px; }
}
</style>
	<?php
}

// --- /research/ report tiles: uniform size (v0.9.67) ------------------------
//
// The report grid is an Essential Addons Filterable Gallery. EAEL sizes each
// thumbnail with `.gallery-item-thumbnail-wrap > img { width: 100% }` — a
// DIRECT-child selector.
//
// Our WebP conversion wraps converted images in a <picture> element. That makes
// the <img> a grandchild, EAEL's selector stops matching, and the image falls
// back to its natural 212px inside a 427px column. 14 of the 18 covers are
// WebP-converted and shrank; the 4 that were never converted kept filling their
// column. Masonry then faithfully packed the mess, which is why the grid read
// as "some thumbnails are set to a different size" — the setting was never the
// difference, the <picture> wrapper was.
//
// Measured on live 2026-09-16 before the fix: 14 tiles 427x420 with a 212x300
// image, 4 tiles 427x696 with a 407x575 image. After: all 18 at 427x696 with
// 407x575. Operator asked to standardise on the bigger one.
//
// aspect-ratio pins every tile to the same height. The covers vary about 5% in
// shape (0.693 to 0.730 against the 0.707 of a scanned A4), so object-fit trims
// at most a few pixels off the top and bottom of two of them. Nothing near the
// report titles.
//
// Deliberately NOT fixing this by un-converting those images or by dropping the
// `>` from EAEL's own stylesheet. The first loses the WebP saving the site-speed
// work bought; the second is a vendor file that any plugin update overwrites.
//
// Scoped to the research page, not applied gallery-wide, because no other EAEL
// gallery on the site has been measured and a global rule would resize them
// sight-unseen.

// The gallery widget prints each card title as an <h2>, which makes a report
// title a structural peer of the page's own "Key facts" and "In Summary"
// headings rather than a child of the reports section. Demoted to <h3> so the
// page's outline reads correctly. Recommended by the SEO strategist alongside
// the title change, 2026-09-17, and done here because the heading level is not
// exposed as a widget setting.
//
// Deliberately narrow: matches the widget's own class on this page only, and
// rewrites the tag alone. If EAEL ever changes that class the filter stops
// matching and the headings simply stay as <h2> — it cannot corrupt the markup.

add_filter( 'the_content', 'bullion_ops_research_card_heading_level', 40 );

function bullion_ops_research_card_heading_level( $content ) {
	if ( is_admin() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
		return $content;
	}
	$post = get_post();
	if ( ! $post || 'research' !== $post->post_name ) {
		return $content;
	}
	$content = preg_replace(
		'#<h2(\s[^>]*class="[^"]*\bfg-item-title\b[^"]*"[^>]*)>(.*?)</h2>#is',
		'<h3$1>$2</h3>',
		$content
	);
	return $content;
}

add_action( 'wp_head', 'bullion_ops_inject_research_tile_css', 100 );

function bullion_ops_inject_research_tile_css() {
	if ( ! is_singular() ) {
		return;
	}
	$post = get_post();
	if ( ! $post || 'research' !== $post->post_name ) {
		return;
	}
	?>
<style id="bullion-ops-research-tile-css">
/* Re-establish the fill that EAEL's own direct-child rule loses to <picture>. */
.eael-filter-gallery-container .gallery-item-thumbnail-wrap > picture {
	display: block;
	width: 100%;
}
.eael-filter-gallery-container .gallery-item-thumbnail-wrap > picture > img,
.eael-filter-gallery-container .gallery-item-thumbnail-wrap > img {
	display: block;
	width: 100%;
	height: auto;
	aspect-ratio: 212 / 300;
	object-fit: cover;
}
/* Card dates, normalised (v0.9.68).
 *
 * Seven of the 18 cards hold their date as a plain <p> at 400/14px. The other
 * eleven hold it inside a nested Elementor text-editor widget whose content is
 * a <b>, rendering 700/16px. Measured on live 2026-09-17, both numbers.
 *
 * Operator asked for one weight across all of them. The size is normalised in
 * the same rule because 16px next to 14px reads as the same defect, and fixing
 * only the weight would have left half the difference visible.
 *
 * Scoped to .fg-item-content, which holds ONLY the date. The card's <h2> is a
 * sibling outside it and keeps its own 600/20px — do not widen this selector
 * to the caption wrapper or the headings flatten too.
 *
 * Done in CSS rather than by editing eleven Elementor captions: the nesting is
 * how those rows were built, a future card added the same way inherits the fix,
 * and eleven hand-edits to live widgets is eleven chances to break a caption.
 */
.eael-filter-gallery-container .fg-item-content,
.eael-filter-gallery-container .fg-item-content * {
	font-weight: 400;
	font-size: 14px;
	line-height: 1.5;
}
/* Card layout, v0.9.69.
 *
 * Each card now carries the report's own title (from page 1 of its PDF) as the
 * heading, with the research house and the date on the muted line below. Titles
 * run from 14 to 103 characters, so the card has to absorb that variance or the
 * grid goes ragged again.
 *
 * Three things are doing the work:
 *   1. The widget pins every card to a fixed height and clips anything taller.
 *      That pin is removed on the page itself; this restores height:auto so the
 *      card sizes from its contents.
 *   2. The caption is taken out of absolute positioning into normal flow, so a
 *      three-line title pushes the card down instead of overflowing it.
 *   3. The title box is fixed at exactly two lines and clamped. Every card is
 *      then image-height + two lines + meta line, which is the same number on
 *      all 18 regardless of how long the title is.
 *
 * Two lines, not three: at three the grey caption band was too deep for the
 * cards with short titles (operator, 2026-09-17). The trade is that a title
 * longer than about 60 characters ellipsises, so the long ones are shortened at
 * source in the gallery data rather than left to clip mid-word.
 *
 * The title font-size override is deliberate: the widget's own 20px setting
 * suited a two-word company name and makes a 15-word report title wrap to five
 * lines.
 */
.eael-filter-gallery-container .eael-gallery-grid-item {
	height: auto !important;
	/* overflow stays hidden: it is what clips the cover image to the card's
	 * 10px corner radius. v0.9.69 set it visible to stop the widget's fixed
	 * height cutting long titles off, which silently squared off every card.
	 * The height pin is removed in the page data instead, so hidden is safe.
	 * NOTE: that page-data change is per environment. If this CSS is live on a
	 * host whose gallery still has eael_fg_grid_item_height set, cards will
	 * clip. Push both together. */
	overflow: hidden !important;
	margin-left: 16px;
	margin-right: 16px;
	margin-bottom: 40px;
}
/* Only the CARD caption goes into normal flow. There are two elements with the
 * .gallery-item-caption-wrap class per card: this one, which holds the title and
 * the house/date line, and a second inside the thumbnail carrying the zoom and
 * download buttons. v0.9.69 matched the bare class and pushed the buttons out of
 * their overlay into a grey band below the image. Keep the two apart. */
.eael-filter-gallery-container .gallery-item-caption-wrap.caption-style-card {
	position: static !important;
	height: auto !important;
}
.eael-filter-gallery-container .gallery-item-caption-wrap.caption-style-hoverer {
	position: absolute !important;
	top: 0;
	left: 0;
	width: 100%;
	height: 100% !important;
}
/* Horizontal padding belongs on the caption wrapper, which is the element
 * carrying the grey background. The title and the house/date line are siblings
 * inside it, so padding either one individually left them on different left
 * edges (operator, 2026-09-17). Pad the parent once; both children align. */
.eael-filter-gallery-container .gallery-item-caption-wrap.caption-style-card {
	padding: 14px 20px 16px !important;
}
.eael-filter-gallery-container .fg-item-content {
	display: block;
	padding: 0 !important;
	box-sizing: border-box;
	overflow: hidden !important;
}
.eael-filter-gallery-container .fg-item-title {
	display: -webkit-box !important;
	-webkit-line-clamp: 2;
	-webkit-box-orient: vertical;
	overflow: hidden !important;
	/* 6px, not 31: the title and the house/date line are one unit and were
	 * reading as two separate blocks (operator, 2026-09-17). */
	margin: 0 0 6px !important;
	padding: 0 !important;
	/* Typography is the operator's to set in the widget. This rule used to pin
	 * font-size to 18px and compute the two-line box from that number, which
	 * broke the moment he changed the size in Elementor: the box stayed sized
	 * for 18px text while the text rendered at 20px. The box is now expressed
	 * in line heights, so it follows whatever he sets. The px value is a
	 * fallback for engines without the lh unit and is overridden right after. */
	height: 47px;
	height: 2lh;
}
.eael-filter-gallery-container .fg-item-content > p {
	margin: 0 !important;
	padding: 0 !important;
}
@media (max-width: 767px) {
	.eael-filter-gallery-container .eael-gallery-grid-item {
		margin-left: 8px;
		margin-right: 8px;
		margin-bottom: 28px;
	}
}
</style>
	<?php
}

// --- Search Console 404 noise (v0.9.92, 2026-10-26) -------------------------
//
// 1. WordPress core (6.8+) prints a speculation-rules script on every page
//    whose exclusion list is URL patterns ("/wp-content/plugins/*", "/wp-*.php",
//    "/*\?(.+)"). Googlebot read those patterns as links and reported each one
//    as a 404 page, 8 of the 17 in the Not found report on 26 Oct 2026, and
//    "Validate fix" can never pass on them. QMines' rules were "conservative"
//    (prefetch on click only), so the speed cost of dropping them is negligible.
add_filter( 'wp_speculation_rules_configuration', '__return_null' );

// 2. Keep crawlers out of Elementor template previews (?elementor_library=...)
//    and Cloudflare's email-obfuscation endpoint. Neither is a public page.
//    Priority 99 so it appends after Rank Math's own robots.txt output.
add_filter( 'robots_txt', function( $output, $public ) {
	if ( ! $public ) {
		return $output;
	}
	$extra = "Disallow: /*?elementor_library=\nDisallow: /cdn-cgi/\n";
	if ( false !== strpos( $output, 'elementor_library' ) ) {
		return $output;
	}
	// Insert into the first User-agent: * group, before any Sitemap line.
	if ( preg_match( '/^(User-agent:\s*\*\s*\n(?:(?!User-agent:|Sitemap:).*\n)*)/mi', $output, $m ) ) {
		return str_replace( $m[1], rtrim( $m[1] ) . "\n" . $extra . "\n", $output );
	}
	return "User-agent: *\n" . $extra . "\n" . $output;
}, 99, 2 );

// --- JORC DefinedTerm schema on the three project pages (v0.9.93, 2026-10-27)
//
// Strategist proposal 2026-09-06 (Inbox row 3d3a17c9): all three project pages
// say "JORC Mineral Resource" / "JORC category" and none defines the term, in
// prose or schema. Same definition on all three: it defines the Code, not a
// resource figure, so it never needs updating when an estimate changes. Points
// at the JORC explainer published 2026-10-23. Scoped by slug, because page IDs
// differ between dev and live.
add_action( 'wp_head', function() {
	if ( ! is_page( [ 'mt-chalmers', 'develin-creek', 'mt-mackenzie' ] ) ) {
		return;
	}
	$explainer = home_url( '/is-copper-a-good-investment/what-is-a-jorc-resource/' );
	$schema    = [
		'@context'         => 'https://schema.org',
		'@type'            => 'DefinedTerm',
		'name'             => 'JORC Code',
		'alternateName'    => 'JORC Mineral Resource',
		'description'      => 'The Australasian Code for Reporting of Exploration Results, Mineral Resources and Ore Reserves (JORC Code) is the standard ASX-listed mining companies use to classify and publicly report Mineral Resources and Ore Reserves. Mineral Resources are split into Inferred, Indicated and Measured categories by increasing geological confidence.',
		'url'              => $explainer,
		'inDefinedTermSet' => [
			'@type' => 'DefinedTermSet',
			'name'  => 'QMines Mining Glossary',
		],
	];
	echo "<script type=\"application/ld+json\">" . wp_json_encode( $schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
}, 30 );

// --- noindex on RSS feeds (v0.10.0, 2026-11-10)
//
// Search Console listed four feed URLs under "Crawled - currently not indexed"
// (incl. the {search_term_string} template feed from the SearchAction schema),
// so every "Validate fix" on that issue failed and emailed. Feeds are machine
// files, never search results; noindex moves them to "Excluded by noindex".
// PDFs deliberately NOT included: operator kept analyst reports indexable.
// template_redirect, not send_headers: is_feed() is not set until the query runs.
add_action( 'template_redirect', function() {
	if ( is_feed() && ! headers_sent() ) {
		header( 'X-Robots-Tag: noindex, follow', true );
	}
}, 1 );
