<?php
/**
 * Frontend Tracking Counters (Google Analytics 4 & Yandex.Metrika)
 * Supports Lazy Loading on user scroll/interaction for 100/100 PageSpeed.
 *
 * @package SeoCoreBest
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Seo_Core_Tracking {

	public function __construct() {
		add_action( 'wp_footer', array( $this, 'render_tracking_scripts' ), 99 );
	}

	/**
	 * Output GA4 and Yandex.Metrika scripts in footer
	 */
	public function render_tracking_scripts() {
		if ( is_admin() || is_preview() ) {
			return;
		}

		// Exclude logged-in administrators/editors if enabled
		if ( Seo_Core_Options::get( 'tracking_exclude_admins', 1 ) && current_user_can( 'edit_posts' ) ) {
			return;
		}

		$ga4_id     = trim( (string) Seo_Core_Options::get( 'tracking_ga4_id', '' ) );
		$metrika_id = trim( (string) Seo_Core_Options::get( 'tracking_metrika_id', '' ) );

		// Fallback to legacy ali_seo_metrika_counter_id if empty
		if ( empty( $metrika_id ) ) {
			$legacy_ym = trim( (string) get_option( 'ali_seo_metrika_counter_id', '' ) );
			if ( ! empty( $legacy_ym ) && is_numeric( $legacy_ym ) ) {
				$metrika_id = $legacy_ym;
			}
		}

		if ( empty( $ga4_id ) && empty( $metrika_id ) ) {
			return;
		}

		$lazy_load = (bool) Seo_Core_Options::get( 'tracking_lazy_load', 1 );
		$delay_ms  = max( 0, intval( Seo_Core_Options::get( 'tracking_lazy_delay', 3500 ) ) );

		$ym_webvisor    = Seo_Core_Options::get( 'metrika_webvisor', 1 ) ? 'true' : 'false';
		$ym_clickmap    = Seo_Core_Options::get( 'metrika_clickmap', 1 ) ? 'true' : 'false';
		$ym_track_links = Seo_Core_Options::get( 'metrika_track_links', 1 ) ? 'true' : 'false';

		if ( $lazy_load ) {
			$this->render_lazy_scripts( $ga4_id, $metrika_id, $delay_ms, $ym_webvisor, $ym_clickmap, $ym_track_links );
		} else {
			$this->render_instant_scripts( $ga4_id, $metrika_id, $ym_webvisor, $ym_clickmap, $ym_track_links );
		}

		// Always output <noscript> pixel for Yandex.Metrika
		if ( ! empty( $metrika_id ) && is_numeric( $metrika_id ) ) {
			echo '<noscript><div><img src="https://mc.yandex.ru/watch/' . esc_attr( $metrika_id ) . '" style="position:absolute; left:-9999px;" alt="" /></div></noscript>' . "\n";
		}
	}

	/**
	 * Lazy-load GA4 and Yandex.Metrika on scroll / mousemove / touch / click or fallback timer
	 */
	protected function render_lazy_scripts( $ga4_id, $metrika_id, $delay_ms, $ym_webvisor, $ym_clickmap, $ym_track_links ) {
		?>
<!-- SEO Core Best: Lazy Tracking Counters -->
<script>
(function() {
	var loaded = false;
	var events = ['scroll', 'mousemove', 'touchstart', 'click', 'keydown'];

	function loadTrackers() {
		if (loaded) return;
		loaded = true;

		events.forEach(function(ev) {
			window.removeEventListener(ev, loadTrackers);
		});

		<?php if ( ! empty( $metrika_id ) && is_numeric( $metrika_id ) ) : ?>
		(function(m,e,t,r,i,k,a){
			m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};
			m[i].l=1*new Date();
			for (var j = 0; j < document.scripts.length; j++) { if (document.scripts[j].src === r) { return; } }
			k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a);
		})(window, document, "script", "https://mc.yandex.ru/metrika/tag.js", "ym");
		ym(<?php echo intval( $metrika_id ); ?>, "init", {
			clickmap: <?php echo $ym_clickmap; ?>,
			trackLinks: <?php echo $ym_track_links; ?>,
			accurateTrackBounce: true,
			webvisor: <?php echo $ym_webvisor; ?>
		});
		<?php endif; ?>

		<?php if ( ! empty( $ga4_id ) ) : ?>
		window.dataLayer = window.dataLayer || [];
		function gtag(){dataLayer.push(arguments);}
		window.gtag = gtag;
		gtag('js', new Date());
		gtag('config', '<?php echo esc_js( $ga4_id ); ?>');
		var g = document.createElement('script');
		g.async = true;
		g.src = 'https://www.googletagmanager.com/gtag/js?id=<?php echo esc_attr( $ga4_id ); ?>';
		document.head.appendChild(g);
		<?php endif; ?>
	}

	events.forEach(function(ev) {
		window.addEventListener(ev, loadTrackers, { passive: true, once: true });
	});

	<?php if ( $delay_ms > 0 ) : ?>
	setTimeout(loadTrackers, <?php echo intval( $delay_ms ); ?>);
	<?php endif; ?>
})();
</script>
		<?php
	}

	/**
	 * Standard instant tracking scripts
	 */
	protected function render_instant_scripts( $ga4_id, $metrika_id, $ym_webvisor, $ym_clickmap, $ym_track_links ) {
		if ( ! empty( $metrika_id ) && is_numeric( $metrika_id ) ) :
			?>
<!-- Yandex.Metrika counter -->
<script type="text/javascript">
(function(m,e,t,r,i,k,a){
	m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};
	m[i].l=1*new Date();
	for (var j = 0; j < document.scripts.length; j++) { if (document.scripts[j].src === r) { return; } }
	k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a);
})(window, document, "script", "https://mc.yandex.ru/metrika/tag.js", "ym");
ym(<?php echo intval( $metrika_id ); ?>, "init", {
	clickmap: <?php echo $ym_clickmap; ?>,
	trackLinks: <?php echo $ym_track_links; ?>,
	accurateTrackBounce: true,
	webvisor: <?php echo $ym_webvisor; ?>
});
</script>
			<?php
		endif;

		if ( ! empty( $ga4_id ) ) :
			?>
<!-- Google Analytics 4 -->
<script async src="https://www.googletagmanager.com/gtag/js?id=<?php echo esc_attr( $ga4_id ); ?>"></script>
<script>
window.dataLayer = window.dataLayer || [];
function gtag(){dataLayer.push(arguments);}
gtag('js', new Date());
gtag('config', '<?php echo esc_js( $ga4_id ); ?>');
</script>
			<?php
		endif;
	}
}
