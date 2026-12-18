<?php
/**
 * Cloud API client for AIS FormGuard.
 *
 * @package AIS_FormGuard
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** AIS FormGuard クラウド API（OpenAPI v0.6.1）との通信。外向きの HTTPS だけを使う。 */
class AISFG_Cloud {

	const LICENSE_CACHE_TTL = HOUR_IN_SECONDS;
	const LICENSE_TRANSIENT = 'aisfg_license_cache';
	const STATE_OPTION      = 'aisfg_license_state';
	const AUTO_OFF_OPTION   = 'aisfg_cloud_auto_off';
	const KEY_ERROR_OPTION  = 'aisfg_cloud_key_error';
	const ACTIVATION_OPTION = 'aisfg_activation_state';

	/** キー無効・ドメイン不一致で連携を OFF にしたときの接続状況の文。 */
	const KEY_ERROR_NOTICE = 'API キーが無効（またはドメイン不一致）のため営業メール判定を OFF にしました。現在は無料版と同じローカル防御で動作しています。';

	/** 未有効化のときの接続状況の文（連携は OFF にしない）。 */
	const UNBOUND_NOTICE = 'キーの保存のときに『このキーを … 専用にします』にチェックを入れて保存してください。';

	/** 未結び付きのまま ON 保存しようとして同意が無いとき。 */
	const CONSENT_REQUIRED_NOTICE = 'API キーは保存しました。『このキーを … 専用にします』にチェックを入れて、もう一度保存してください。';

	/** キーが別ドメインに固定済みのとき。 */
	const DOMAIN_IN_USE_NOTICE = 'このキーは他のサイト（ドメイン）で使われています。';

	/**
	 * Message for a key that cannot be used, by server error code.
	 *
	 * @param string $code Error code.
	 * @return string
	 */
	public static function key_error_notice( $code ) {
		if ( 'invalid_api_key' === $code ) {
			return __( 'この API キーは見つかりません。営業メール判定を OFF にしました。現在は無料版と同じローカル防御で動作しています。', 'ais-formguard' );
		}
		if ( 'domain_mismatch' === $code ) {
			return self::DOMAIN_IN_USE_NOTICE;
		}
		return self::KEY_ERROR_NOTICE;
	}

	/**
	 * Reasons that must not turn the integration off. The key is saved and waiting.
	 *
	 * @param string $reason Ticket reason.
	 * @return bool
	 */
	public static function reason_keeps_cloud_on( $reason ) {
		return in_array( (string) $reason, array( 'not_started', 'unactivated' ), true );
	}

	/**
	 * Extra sentence for a ticket reason. Empty when the state label is enough.
	 *
	 * @param array $ticket Ticket payload.
	 * @return string
	 */
	public static function ticket_notice( array $ticket ) {
		$reason = isset( $ticket['reason'] ) ? (string) $ticket['reason'] : '';
		if ( 'not_started' === $reason ) {
			$from = isset( $ticket['available_from'] ) ? (int) $ticket['available_from'] : 0;
			if ( $from <= 0 && isset( $ticket['period_start'] ) ) {
				$from = (int) $ticket['period_start'];
			}
			$date = self::format_jst_date( $from );
			if ( '' === $date ) {
				return __( '利用開始日より前のため、営業メール判定はまだ使えません。', 'ais-formguard' );
			}
			/* translators: %s: start date, for example 2026年12月01日. */
			return sprintf( __( '%sから利用できます。', 'ais-formguard' ), $date );
		}
		if ( 'activation_expired' === $reason ) {
			return __( '購入日から1年以内に利用開始されなかったため、このキーは使えません。', 'ais-formguard' );
		}
		if ( 'stopped' === $reason ) {
			return __( 'このキーは停止されています。', 'ais-formguard' );
		}
		if ( 'expired' === $reason ) {
			return __( '有効期限が過ぎています。', 'ais-formguard' );
		}
		if ( 'unactivated' === $reason ) {
			$deadline = isset( $ticket['activation_deadline'] ) ? self::format_jst_date( (int) $ticket['activation_deadline'] ) : '';
			if ( '' === $deadline ) {
				return __( 'まだ利用開始されていません。購入日から1年以内に利用を開始してください。', 'ais-formguard' );
			}
			/* translators: %s: activation deadline, for example 2027年11月19日. */
			return sprintf( __( 'まだ利用開始されていません。有効化期限は%sです。', 'ais-formguard' ), $deadline );
		}
		return '';
	}

	/**
	 * Label for a ticket, preferring the detailed reason when the server sent one.
	 *
	 * @param array $ticket Ticket payload.
	 * @return string
	 */
	public static function ticket_reason_label( array $ticket ) {
		$reason = isset( $ticket['reason'] ) ? (string) $ticket['reason'] : '';
		$labels = array(
			'active'             => __( '有効', 'ais-formguard' ),
			'exhausted'          => __( '回数切れ', 'ais-formguard' ),
			'expired'            => __( '期限切れ', 'ais-formguard' ),
			'not_started'        => __( '利用開始前', 'ais-formguard' ),
			'activation_expired' => __( '有効化期限切れ', 'ais-formguard' ),
			'unactivated'        => __( '未利用開始', 'ais-formguard' ),
			'stopped'            => __( '停止', 'ais-formguard' ),
			'unbound'            => __( '未有効化', 'ais-formguard' ),
			'inactive'           => __( '無効／未購入', 'ais-formguard' ),
		);
		if ( '' !== $reason && isset( $labels[ $reason ] ) ) {
			return $labels[ $reason ];
		}
		$state = isset( $ticket['state'] ) ? (string) $ticket['state'] : '';
		return self::ticket_state_label( $state );
	}

	/**
	 * Sentence for a known auto-off reason. Empty keeps the generic sentence
	 * (missing or unknown reason, including a 1.0.1 server).
	 *
	 * @param string $reason Ticket reason.
	 * @return string
	 */
	public static function auto_off_reason_text( $reason ) {
		$reason = (string) $reason;
		if ( '' === $reason || self::reason_keeps_cloud_on( $reason ) ) {
			return '';
		}
		$ticket = array( 'reason' => $reason );
		$notice = self::ticket_notice( $ticket );
		if ( '' === $notice ) {
			return '';
		}
		$label = self::ticket_reason_label( $ticket );
		if ( '' === $label ) {
			return $notice;
		}
		return $label . '。' . $notice;
	}

	/** 製品ページ（初回購入リンクの既定先）。 */
	const PRODUCT_PAGE_URL = 'https://www.aistream.co.jp/ais-form-guard/';

	/**
	 * 本番購入ページ URL。DEV やローカルは AISFG_PURCHASE_PAGE_URL 定数で上書きする。
	 */
	const PURCHASE_PAGE_URL = 'https://d3a2ozkjmvji3q.cloudfront.net/buy.html';

	/**
	 * 本番 API URL（末尾スラッシュなし）。DEV やローカルは AISFG_API_URL 定数で上書きする。
	 */
	const PROD_API_URL = 'https://vtrsplxud8.execute-api.ap-northeast-1.amazonaws.com/prod'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- REST API endpoint, not offloaded assets.

	/**
	 * 設定の自動更新中か。update_option フックの再入を防ぐ。
	 *
	 * @var bool
	 */
	private static $updating_settings = false;

	/**
	 * 同一リクエスト内で不正 URL 警告を既に出したか。
	 *
	 * @var bool
	 */
	private static $invalid_api_url_warned = false;

	/**
	 * Register hooks.
	 */
	public static function init() {
		self::maybe_migrate_drop_cloud_url();
		self::maybe_migrate_settings_050();
		self::maybe_migrate_cloud_timeout_default();
		add_action( 'update_option_' . AISFG_Settings::OPTION, array( __CLASS__, 'settings_updated' ), 10, 2 );
		add_filter( 'pre_update_option_' . AISFG_Settings::OPTION, array( __CLASS__, 'bind_on_unchanged_save' ), 10, 2 );
	}

	/**
	 * Built-in default API base URL (PROD if set, otherwise empty / unconfigured).
	 */
	private static function default_api_url() {
		return ( '' !== self::PROD_API_URL ) ? self::PROD_API_URL : '';
	}

	/**
	 * Validate and normalize an API base URL. Falls back to default on failure.
	 *
	 * @param mixed $u Candidate URL.
	 * @return string
	 */
	private static function sanitize_api_url( $u ) {
		$fallback = self::default_api_url();
		if ( ! is_string( $u ) ) {
			self::warn_invalid_api_url( $u );
			return $fallback;
		}
		$u = trim( $u );
		if ( '' === $u ) {
			return $fallback;
		}
		$p = wp_parse_url( $u );
		if ( ! is_array( $p )
			|| empty( $p['scheme'] )
			|| 'https' !== $p['scheme']
			|| empty( $p['host'] )
			|| isset( $p['user'] )
			|| isset( $p['pass'] )
			|| isset( $p['query'] )
			|| isset( $p['fragment'] )
		) {
			self::warn_invalid_api_url( $u );
			return $fallback;
		}
		return rtrim( $u, '/' );
	}

	/**
	 * Log one-line warning when WP_DEBUG is on. Never logs credentials.
	 *
	 * @param mixed $u Rejected value.
	 */
	private static function warn_invalid_api_url( $u ) {
		if ( self::$invalid_api_url_warned ) {
			return;
		}
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}
		$host = '';
		if ( is_string( $u ) ) {
			$p = wp_parse_url( $u );
			if ( is_array( $p ) && ! empty( $p['host'] ) && is_string( $p['host'] ) ) {
				$host = $p['host'];
			}
		}
		$msg = 'AIS FormGuard: invalid API URL rejected; using default.';
		if ( '' !== $host ) {
			$msg .= ' host=' . $host;
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-only diagnostic; host only.
		error_log( $msg );
		self::$invalid_api_url_warned = true;
	}

	/**
	 * Reset the once-per-request invalid-URL warning (PHPUnit).
	 */
	public static function reset_invalid_api_url_warning() {
		self::$invalid_api_url_warned = false;
	}

	/**
	 * Resolved cloud API base URL (no trailing slash). Empty when unconfigured.
	 *
	 * Override with wp-config.php constant AISFG_API_URL and/or the
	 * aisfg_api_url filter. Values are re-validated; invalid ones fall back
	 * to the built-in default (PROD or empty).
	 *
	 * @return string
	 */
	public static function api_url() {
		$base = self::default_api_url();
		if ( defined( 'AISFG_API_URL' ) ) {
			$base = self::sanitize_api_url( AISFG_API_URL );
		}
		/**
		 * Filter the cloud API base URL.
		 *
		 * @param string $base Resolved base URL (no trailing slash).
		 */
		$filtered = apply_filters( 'aisfg_api_url', $base );
		return self::sanitize_api_url( $filtered );
	}

	/**
	 * Whether a non-empty API base URL is available.
	 *
	 * @return bool
	 */
	public static function api_ready() {
		return '' !== self::api_url();
	}

	/**
	 * Whether the resolved API URL differs from the built-in default.
	 *
	 * @return bool
	 */
	public static function is_custom_api_url() {
		$url = self::api_url();
		return '' !== $url && self::default_api_url() !== $url;
	}

	/**
	 * Product page URL for text links.
	 *
	 * @return string
	 */
	public static function product_page_url() {
		/**
		 * Filter the product page URL shown in settings (text link).
		 *
		 * @param string $url Default product page URL.
		 */
		$filtered = apply_filters( 'aisfg_product_page_url', self::PRODUCT_PAGE_URL );
		return self::sanitize_public_https_url( $filtered, self::PRODUCT_PAGE_URL );
	}

	/**
	 * Accept a public https URL and strip query/fragment. Invalid values become ''.
	 *
	 * @param mixed $url Candidate.
	 * @return string
	 */
	public static function resolve_purchase_page_url( $url ) {
		if ( ! is_string( $url ) ) {
			return '';
		}
		$url = esc_url_raw( trim( $url ), array( 'https' ) );
		if ( '' === $url ) {
			return '';
		}
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) || empty( $p['scheme'] ) || 'https' !== $p['scheme'] || empty( $p['host'] ) ) {
			return '';
		}
		$port = isset( $p['port'] ) ? ':' . (int) $p['port'] : '';
		$path = isset( $p['path'] ) ? $p['path'] : '';
		return 'https://' . $p['host'] . $port . $path;
	}

	/**
	 * Purchase page URL (constant, then filter, then validation). Empty when unset.
	 *
	 * @return string
	 */
	public static function purchase_page_url() {
		$raw = defined( 'AISFG_PURCHASE_PAGE_URL' ) ? AISFG_PURCHASE_PAGE_URL : self::PURCHASE_PAGE_URL;
		/**
		 * Filter the purchase page URL shown in settings (button link).
		 *
		 * @param string $url Default purchase page URL.
		 */
		$filtered = apply_filters( 'aisfg_purchase_page_url', $raw );
		return self::resolve_purchase_page_url( $filtered );
	}

	/**
	 * Opaque purchase lookup value derived from the API key. Not the key itself.
	 *
	 * @param string $key API key sent as X-API-Key.
	 * @return string
	 */
	public static function purchase_ref( $key ) {
		return substr( hash( 'sha256', 'aisfg-purchase-ref:v1:' . (string) $key ), 0, 32 );
	}

	/**
	 * Normalize a site URL or host the same way activations does on the server
	 * (lowercase, no trailing dot, no leading www).
	 *
	 * @param mixed $value Site URL or host.
	 * @return string
	 */
	public static function normalize_domain( $value ) {
		$raw = trim( (string) $value );
		if ( '' === $raw ) {
			return '';
		}
		if ( false === strpos( $raw, '://' ) ) {
			$raw = 'https://' . $raw;
		}
		$host = wp_parse_url( $raw, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return '';
		}
		$host = strtolower( $host );
		$host = rtrim( $host, '.' );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}
		return $host;
	}

	/**
	 * Site host for the purchase page (lowercase, no trailing dot, no leading www).
	 *
	 * @return string
	 */
	public static function purchase_domain() {
		return self::normalize_domain( home_url() );
	}

	/**
	 * Whether bound_domain is this site after the same normalization as activations.
	 *
	 * @param mixed $bound_domain Server-side bound_domain.
	 * @return bool
	 */
	public static function domain_matches_site( $bound_domain ) {
		$bound = self::normalize_domain( $bound_domain );
		$site  = self::purchase_domain();
		return '' !== $bound && $bound === $site;
	}

	/**
	 * Browser-only purchase page URL. No HTTP from this site.
	 *
	 * @param array $s Plugin settings.
	 * @return string
	 */
	public static function purchase_page_link( array $s ) {
		$url = self::purchase_page_url();
		if ( '' === $url ) {
			return '';
		}
		$key = isset( $s['cloud_key'] ) ? (string) $s['cloud_key'] : '';
		if ( '' === $key ) {
			return $url;
		}
		return $url . '#r=' . self::purchase_ref( $key ) . '&d=' . rawurlencode( self::purchase_domain() );
	}

	/**
	 * Accept a public https URL, otherwise return $fallback.
	 *
	 * @param mixed  $url      Candidate.
	 * @param string $fallback Fallback URL.
	 * @return string
	 */
	private static function sanitize_public_https_url( $url, $fallback ) {
		if ( ! is_string( $url ) ) {
			return $fallback;
		}
		$url = esc_url_raw( trim( $url ), array( 'https' ) );
		if ( '' === $url ) {
			return $fallback;
		}
		$p = wp_parse_url( $url );
		if ( ! is_array( $p ) || empty( $p['scheme'] ) || 'https' !== $p['scheme'] || empty( $p['host'] ) ) {
			return $fallback;
		}
		return $url;
	}

	/**
	 * Drop legacy cloud_url from saved settings (idempotent). No HTTP.
	 *
	 * When the old URL is empty or differs from api_url(), pause/auto-off
	 * options and the license transient keyed by the old URL are removed, and
	 * cloud_enabled is turned off so the admin re-runs the connection test.
	 */
	public static function maybe_migrate_drop_cloud_url() {
		static $migrating = false;
		if ( $migrating ) {
			return;
		}

		$saved = get_option( AISFG_Settings::OPTION, array() );
		if ( ! is_array( $saved ) || ! array_key_exists( 'cloud_url', $saved ) ) {
			return;
		}

		$migrating = true;
		try {
			$old_url = rtrim( (string) $saved['cloud_url'], '/' );
			$new_url = self::api_url();
			$key     = isset( $saved['cloud_key'] ) ? (string) $saved['cloud_key'] : '';

			if ( '' === $old_url || $old_url !== $new_url ) {
				delete_option( self::STATE_OPTION );
				delete_option( self::AUTO_OFF_OPTION );
				delete_option( self::KEY_ERROR_OPTION );
				$old_raw = $old_url . "\0" . $key . "\0" . home_url();
				delete_transient( self::LICENSE_TRANSIENT . '_' . md5( $old_raw ) );
				$saved['cloud_enabled'] = 0;
			}

			unset( $saved['cloud_url'] );
			self::$updating_settings = true;
			try {
				update_option( AISFG_Settings::OPTION, $saved );
			} finally {
				self::$updating_settings = false;
			}
		} finally {
			$migrating = false;
		}
	}

	/**
	 * Drop the body-consent setting and turn off integration that had been ON without it.
	 * Reads the raw option (not AISFG_Settings::get()). No HTTP.
	 */
	public static function maybe_migrate_settings_050() {
		static $migrating = false;
		if ( $migrating ) {
			return;
		}
		$settings_ver = (string) get_option( 'aisfg_settings_version' );
		if ( '1.0.0' === $settings_ver ) {
			return;
		}
		// Pre-1.0.0 marker from internal builds: already migrated; just renumber.
		if ( '0.5.0' === $settings_ver ) {
			update_option( 'aisfg_settings_version', '1.0.0', false );
			return;
		}

		$migrating = true;
		try {
			$saved = get_option( AISFG_Settings::OPTION );
			if ( ! is_array( $saved ) ) {
				delete_option( 'aisfg_plan_catalog_cache' );
				update_option( 'aisfg_settings_version', '1.0.0', false );
				return;
			}

			$should_turn_off = ! empty( $saved['cloud_enabled'] ) && empty( $saved['send_body'] );
			if ( $should_turn_off ) {
				$saved['cloud_enabled'] = 0;
			}
			unset( $saved['send_body'] );
			self::$updating_settings = true;
			try {
				update_option( AISFG_Settings::OPTION, $saved );
			} finally {
				self::$updating_settings = false;
			}

			$after = get_option( AISFG_Settings::OPTION );
			if ( ! is_array( $after ) || array_key_exists( 'send_body', $after ) ) {
				return;
			}
			if ( $should_turn_off && ! empty( $after['cloud_enabled'] ) ) {
				return;
			}

			if ( $should_turn_off ) {
				update_option( 'aisfg_body_consent_notice', 1, false );
			}
			delete_option( 'aisfg_plan_catalog_cache' );
			update_option( 'aisfg_settings_version', '1.0.0', false );
		} finally {
			$migrating = false;
		}
	}

	/**
	 * Raise the saved cloud_timeout from the old default (3) to 10, once.
	 * Custom values (4-9, 10, 15, missing key) are left unchanged. No HTTP.
	 */
	public static function maybe_migrate_cloud_timeout_default() {
		static $migrating = false;
		if ( $migrating ) {
			return;
		}
		if ( get_option( 'aisfg_migrated_cloud_timeout' ) ) {
			return;
		}

		$migrating = true;
		try {
			$saved      = get_option( AISFG_Settings::OPTION );
			$needs_bump = is_array( $saved )
				&& array_key_exists( 'cloud_timeout', $saved )
				&& 3 === (int) $saved['cloud_timeout'];

			if ( ! $needs_bump ) {
				update_option( 'aisfg_migrated_cloud_timeout', 1, false );
				return;
			}

			$saved['cloud_timeout']  = 10;
			self::$updating_settings = true;
			try {
				update_option( AISFG_Settings::OPTION, $saved );
			} finally {
				self::$updating_settings = false;
			}

			$after = get_option( AISFG_Settings::OPTION );
			if ( ! is_array( $after ) || 10 !== (int) ( $after['cloud_timeout'] ?? 0 ) ) {
				return;
			}

			update_option( 'aisfg_migrated_cloud_timeout', 1, false );
		} finally {
			$migrating = false;
		}
	}

	/**
	 * Whether cloud evaluation is configured.
	 *
	 * @param array $s Parameter.
	 */
	public static function configured( array $s ) {
		return self::api_ready() && ! empty( $s['cloud_enabled'] ) && '' !== $s['cloud_key'];
	}

	/**
	 * Whether this key is not yet bound to this site.
	 * Uses the persisted activation state and the license transient only
	 * (no HTTP) so form submit never triggers licenses just to decide
	 * whether to evaluate.
	 *
	 * @param array $s Parameter.
	 */
	public static function unbound( array $s ) {
		if ( 'bound' === self::activation_state( $s ) ) {
			return false;
		}
		if ( 'unbound' === self::activation_state( $s ) ) {
			return true;
		}
		$cached = get_transient( self::license_cache_key( $s ) );
		if ( ! is_array( $cached ) || empty( $cached['site_id'] ) || ! isset( $cached['ticket']['state'] ) ) {
			return false;
		}
		if ( self::domain_matches_site( isset( $cached['bound_domain'] ) ? $cached['bound_domain'] : '' ) ) {
			return false;
		}
		return 'unbound' === (string) $cached['ticket']['state'];
	}

	/**
	 * Persisted activation state for this key and site: bound, unbound, or empty.
	 *
	 * @param array $s Plugin settings.
	 * @return string
	 */
	public static function activation_state( array $s ) {
		$st = get_option( self::ACTIVATION_OPTION );
		if ( ! is_array( $st ) || ! isset( $st['state'], $st['scope'] ) || self::scope( $s ) !== $st['scope'] ) {
			return '';
		}
		$state = (string) $st['state'];
		return in_array( $state, array( 'bound', 'unbound' ), true ) ? $state : '';
	}

	/**
	 * Whether local cache or persisted state already shows this key bound here.
	 *
	 * @param array $s Plugin settings.
	 * @return bool
	 */
	public static function is_locally_bound( array $s ) {
		if ( 'bound' === self::activation_state( $s ) ) {
			return true;
		}
		$cached = get_transient( self::license_cache_key( $s ) );
		if ( ! is_array( $cached ) ) {
			return false;
		}
		return self::domain_matches_site( isset( $cached['bound_domain'] ) ? $cached['bound_domain'] : '' );
	}

	/**
	 * Whether the domain-bind consent row should be shown.
	 * Hidden only when this key is already bound to this site
	 * (`is_locally_bound`). First visit, unsaved, unbound, unknown
	 * state, and other-domain: shown so the administrator can read
	 * and consent before the first save. No HTTP.
	 *
	 * @param array $s Plugin settings.
	 * @return bool
	 */
	public static function needs_domain_consent( array $s ) {
		return ! self::is_locally_bound( $s );
	}

	/**
	 * Bound domain for display, from license payload or persisted state.
	 *
	 * @param array      $s   Plugin settings.
	 * @param array|null $lic License payload when already loaded.
	 * @return string
	 */
	public static function bound_domain_label( array $s, $lic = null ) {
		if ( is_array( $lic ) && self::domain_matches_site( isset( $lic['bound_domain'] ) ? $lic['bound_domain'] : '' ) ) {
			return self::normalize_domain( $lic['bound_domain'] );
		}
		$st = get_option( self::ACTIVATION_OPTION );
		if ( is_array( $st ) && isset( $st['state'], $st['scope'], $st['bound_domain'] ) && 'bound' === $st['state'] && self::scope( $s ) === $st['scope'] ) {
			$bound = self::normalize_domain( $st['bound_domain'] );
			if ( '' !== $bound ) {
				return $bound;
			}
		}
		$cached = get_transient( self::license_cache_key( $s ) );
		if ( is_array( $cached ) && self::domain_matches_site( isset( $cached['bound_domain'] ) ? $cached['bound_domain'] : '' ) ) {
			return self::normalize_domain( $cached['bound_domain'] );
		}
		return '';
	}

	/**
	 * Remember bound / unbound for this key and site.
	 *
	 * @param array  $s            Plugin settings.
	 * @param string $state        bound or unbound.
	 * @param string $bound_domain Normalized domain when bound.
	 */
	private static function mark_activation( array $s, $state, $bound_domain = '' ) {
		if ( ! in_array( $state, array( 'bound', 'unbound' ), true ) ) {
			return;
		}
		update_option(
			self::ACTIVATION_OPTION,
			array(
				'state'        => $state,
				'scope'        => self::scope( $s ),
				'bound_domain' => 'bound' === $state ? self::normalize_domain( $bound_domain ) : '',
			),
			false
		);
	}

	/**
	 * Update persisted activation from a licenses / activations payload.
	 *
	 * @param array $s Plugin settings.
	 * @param array $d License payload.
	 */
	private static function sync_activation_from_license( array $s, array $d ) {
		$bound = isset( $d['bound_domain'] ) ? (string) $d['bound_domain'] : '';
		if ( self::domain_matches_site( $bound ) ) {
			self::mark_activation( $s, 'bound', $bound );
			return;
		}
		$state = isset( $d['ticket']['state'] ) ? (string) $d['ticket']['state'] : '';
		if ( '' === self::normalize_domain( $bound ) || 'unbound' === $state ) {
			self::mark_activation( $s, 'unbound' );
		}
	}

	/*
	 * ---------- クラウド判定の一時停止（expired / inactive）----------
	 * 状態はサーバーが判断する。not_started / unactivated は営業メール判定を OFF にしない。
	 * それ以外の expired / inactive は自動 OFF する。理由が分かるときはその文を出し、
	 * 理由が無い、または未知のときは汎用文のままにする。
	 */

	/**
	 * Scope.
	 *
	 * @param array $s Parameter.
	 */
	private static function scope( array $s ) {
		return md5( self::api_url() . "\0" . (string) $s['cloud_key'] . "\0" . home_url() );
	}

	/**
	 * Is pause state.
	 *
	 * @param mixed $state Parameter.
	 */
	private static function is_pause_state( $state ) {
		return in_array( (string) $state, array( 'expired', 'inactive' ), true );
	}

	/**
	 * Paused state.
	 *
	 * @param array $s Parameter.
	 */
	private static function paused_state( array $s ) {
		$st = get_option( self::STATE_OPTION );
		if ( is_array( $st ) && isset( $st['state'], $st['scope'] ) && self::is_pause_state( $st['state'] ) && self::scope( $s ) === $st['scope'] ) {
			return (string) $st['state'];
		}
		return self::migrate_paused_from_cache( $s );
	}

	/**
	 * Is expired.
	 *
	 * @param array $s Parameter.
	 */
	public static function is_expired( array $s ) {
		return 'expired' === self::paused_state( $s );
	}

	/**
	 * Migrate paused from cache.
	 *
	 * @param array $s Parameter.
	 */
	private static function migrate_paused_from_cache( array $s ) {
		$cached = get_transient( self::license_cache_key( $s ) );
		if ( ! is_array( $cached ) || ! isset( $cached['ticket']['state'] ) || ! self::is_pause_state( $cached['ticket']['state'] ) ) {
			return '';
		}
		$cached_reason = isset( $cached['ticket']['reason'] ) ? (string) $cached['ticket']['reason'] : '';
		if ( self::reason_keeps_cloud_on( $cached_reason ) ) {
			return '';
		}
		$state = (string) $cached['ticket']['state'];
		self::mark_paused( $s, $state );
		self::auto_disable( $s, $state, $cached_reason );
		return $state;
	}

	/**
	 * Paused.
	 *
	 * @param array $s Parameter.
	 */
	public static function paused( array $s ) {
		return '' !== self::paused_state( $s );
	}

	/**
	 * Mark paused.
	 *
	 * @param array $s Parameter.
	 * @param mixed $state Parameter.
	 */
	private static function mark_paused( array $s, $state ) {
		if ( ! self::is_pause_state( $state ) ) {
			return;
		}
		update_option(
			self::STATE_OPTION,
			array(
				'state'      => (string) $state,
				'scope'      => self::scope( $s ),
				'checked_at' => time(),
			),
			false
		);
	}

	/**
	 * Turn cloud_enabled off without recording auto-off (key/domain errors).
	 */
	private static function force_disable() {
		$current = AISFG_Settings::get();
		if ( empty( $current['cloud_enabled'] ) ) {
			return;
		}
		self::$updating_settings = true;
		try {
			update_option(
				AISFG_Settings::OPTION,
				array_merge( $current, array( 'cloud_enabled' => 0 ) )
			);
		} finally {
			self::$updating_settings = false;
		}
	}

	/**
	 * Error codes that mean the key or site is not allowed (not transient).
	 *
	 * @param mixed $code Parameter.
	 */
	private static function is_key_error_code( $code ) {
		return in_array( (string) $code, array( 'invalid_api_key', 'domain_mismatch' ), true );
	}

	/**
	 * Record a key/domain error, then turn the integration off.
	 *
	 * @param array  $s    Plugin settings.
	 * @param string $code Error code from the server.
	 */
	private static function record_key_error( array $s, $code ) {
		if ( ! self::is_key_error_code( $code ) ) {
			return;
		}
		update_option(
			self::KEY_ERROR_OPTION,
			array(
				'code'  => (string) $code,
				'scope' => self::scope( $s ),
			),
			false
		);
		self::force_disable();
	}

	/**
	 * Key/domain error code recorded for this site, or empty.
	 *
	 * @param array $s Plugin settings.
	 * @return string
	 */
	public static function key_error_state( array $s ) {
		$st = get_option( self::KEY_ERROR_OPTION );
		if ( ! is_array( $st ) || ! isset( $st['code'], $st['scope'] ) || self::scope( $s ) !== $st['scope'] ) {
			return '';
		}
		return self::is_key_error_code( $st['code'] ) ? (string) $st['code'] : '';
	}

	/**
	 * Forget a recorded key/domain error.
	 */
	private static function clear_key_error() {
		delete_option( self::KEY_ERROR_OPTION );
	}

	/**
	 * If the cached ticket period has already ended, recheck licenses/current
	 * (at most once per hour) before sending an evaluation. Auto-off only when
	 * the fresh ticket is expired or inactive and the reason does not keep
	 * the integration on.
	 *
	 * @param array $s Plugin settings.
	 * @return bool True when sending must stop for this request.
	 */
	private static function disable_if_period_ended( array $s ) {
		$current = AISFG_Settings::get();
		if ( empty( $current['cloud_enabled'] ) ) {
			return false;
		}
		$cache_key = self::license_cache_key( $s );
		$cached    = get_transient( $cache_key );
		if ( ! is_array( $cached ) || ! isset( $cached['ticket'] ) || ! is_array( $cached['ticket'] ) ) {
			return false;
		}
		$end = isset( $cached['ticket']['period_end'] ) ? (int) $cached['ticket']['period_end'] : 0;
		if ( $end <= 0 || $end >= time() ) {
			return false;
		}
		$next     = isset( $cached['ticket']['next'] ) && is_array( $cached['ticket']['next'] ) ? $cached['ticket']['next'] : array();
		$next_end = isset( $next['period_end'] ) ? (int) $next['period_end'] : 0;
		if ( $next_end > time() ) {
			delete_transient( $cache_key );
			return false;
		}

		$recheck_key = 'aisfg_period_recheck_' . md5( self::scope( $s ) );
		if ( false !== get_transient( $recheck_key ) ) {
			delete_transient( $cache_key );
			return true;
		}
		set_transient( $recheck_key, 1, HOUR_IN_SECONDS );

		list( $d, $err, $err_code ) = self::license( $s, true );
		unset( $err, $err_code );

		if ( ! is_array( $d ) || ! isset( $d['ticket'] ) || ! is_array( $d['ticket'] ) ) {
			delete_transient( $cache_key );
			return true;
		}

		$state  = isset( $d['ticket']['state'] ) ? (string) $d['ticket']['state'] : '';
		$reason = isset( $d['ticket']['reason'] ) ? (string) $d['ticket']['reason'] : '';
		if ( self::reason_keeps_cloud_on( $reason ) ) {
			return false;
		}
		if ( self::is_pause_state( $state ) ) {
			self::mark_paused( $s, $state );
			self::auto_disable( $s, $state, $reason );
			return true;
		}

		$fresh_end      = isset( $d['ticket']['period_end'] ) ? (int) $d['ticket']['period_end'] : 0;
		$fresh_next     = isset( $d['ticket']['next'] ) && is_array( $d['ticket']['next'] ) ? $d['ticket']['next'] : array();
		$fresh_next_end = isset( $fresh_next['period_end'] ) ? (int) $fresh_next['period_end'] : 0;
		if ( $fresh_end > time() || $fresh_next_end > time() ) {
			return false;
		}

		delete_transient( $cache_key );
		return true;
	}

	/**
	 * Auto disable for expired/inactive only, and record aisfg_cloud_auto_off.
	 * not_started / unactivated stay on.
	 *
	 * @param array  $s      Plugin settings.
	 * @param string $state  Ticket or ai_status (expired|inactive).
	 * @param string $reason Ticket reason when the server sent one.
	 */
	private static function auto_disable( array $s, $state, $reason = '' ) {
		if ( self::reason_keeps_cloud_on( $reason ) || ! self::is_pause_state( $state ) ) {
			return;
		}
		$reason = (string) $reason;
		$scope  = self::scope( $s );
		$record = array(
			'state' => (string) $state,
			'scope' => $scope,
			'at'    => time(),
		);
		if ( '' !== $reason ) {
			$record['reason'] = $reason;
		}
		$current = AISFG_Settings::get();
		if ( empty( $current['cloud_enabled'] ) ) {
			self::note_auto_off_reason( $scope, $reason );
			return;
		}
		self::force_disable();
		update_option( self::AUTO_OFF_OPTION, $record, false );
	}

	/**
	 * Fill in a reason on an auto-off record written earlier in this save.
	 * A manual off has no record, so it stays unrecorded.
	 *
	 * @param string $scope  Settings scope.
	 * @param string $reason Ticket reason.
	 */
	private static function note_auto_off_reason( $scope, $reason ) {
		if ( '' === $reason ) {
			return;
		}
		$existing = get_option( self::AUTO_OFF_OPTION );
		if ( ! is_array( $existing ) || ! isset( $existing['scope'] ) || $scope !== $existing['scope'] ) {
			return;
		}
		if ( isset( $existing['reason'] ) && '' !== (string) $existing['reason'] ) {
			return;
		}
		$existing['reason'] = $reason;
		update_option( self::AUTO_OFF_OPTION, $existing, false );
	}

	/**
	 * Reason stored with the auto-off record for this key and site, or empty.
	 *
	 * @param array $s Plugin settings.
	 * @return string
	 */
	public static function auto_off_reason( array $s ) {
		$auto_off = get_option( self::AUTO_OFF_OPTION );
		if ( ! is_array( $auto_off ) || ! isset( $auto_off['scope'] ) || self::scope( $s ) !== $auto_off['scope'] ) {
			return '';
		}
		return isset( $auto_off['reason'] ) ? (string) $auto_off['reason'] : '';
	}

	/**
	 * Auto off state.
	 *
	 * @param array $s Parameter.
	 */
	public static function auto_off_state( array $s ) {
		$auto_off = get_option( self::AUTO_OFF_OPTION );
		if ( ! is_array( $auto_off ) || ! isset( $auto_off['state'], $auto_off['scope'] ) || self::scope( $s ) !== $auto_off['scope'] ) {
			return '';
		}
		return (string) $auto_off['state'];
	}

	/**
	 * Resume.
	 *
	 * @param mixed $only_auto_off Parameter.
	 */
	public static function resume( $only_auto_off = false ) {
		$current = AISFG_Settings::get();
		if ( $only_auto_off && '' === self::auto_off_state( $current ) ) {
			return false;
		}
		if ( empty( $current['cloud_enabled'] ) ) {
			self::$updating_settings = true;
			try {
				update_option(
					AISFG_Settings::OPTION,
					array_merge( $current, array( 'cloud_enabled' => 1 ) )
				);
			} finally {
				self::$updating_settings = false;
			}
		}
		delete_option( self::AUTO_OFF_OPTION );
		delete_option( self::STATE_OPTION );
		self::clear_key_error();
		return true;
	}

	/**
	 * Remember.
	 *
	 * @param array $s Parameter.
	 * @param array $d Parameter.
	 */
	private static function remember( array $s, array $d ) {
		self::sync_activation_from_license( $s, $d );
		$reason = isset( $d['ticket']['reason'] ) ? (string) $d['ticket']['reason'] : '';
		if ( self::reason_keeps_cloud_on( $reason ) ) {
			delete_option( self::STATE_OPTION );
		} elseif ( isset( $d['ticket']['state'] ) && self::is_pause_state( $d['ticket']['state'] ) ) {
			self::mark_paused( $s, (string) $d['ticket']['state'] );
			self::auto_disable( $s, (string) $d['ticket']['state'], $reason );
		} else {
			delete_option( self::STATE_OPTION );
		}
	}

	/**
	 * Cache ttl.
	 */
	private static function cache_ttl() {
		return self::LICENSE_CACHE_TTL;
	}

	/**
	 * Mask text.
	 *
	 * @param mixed $text Parameter.
	 * @param mixed $max Parameter.
	 */
	public static function mask_text( $text, $max = 2000 ) {
		$t = (string) $text;
		$t = preg_replace( '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/u', '[メール]', $t );
		$t = preg_replace( '/\+\d{1,3}[-\s]?\d{1,4}[-\s]?\d{1,4}[-\s]?\d{3,4}/u', '[電話]', $t );
		$t = preg_replace( '/(?<![0-9])0\d{1,4}[-\s]?\d{1,4}[-\s]?\d{3,4}(?![0-9])/u', '[電話]', $t );
		return mb_substr( $t, 0, $max );
	}

	/**
	 * Request.
	 *
	 * @param array $s Parameter.
	 * @param mixed $method Parameter.
	 * @param mixed $path Parameter.
	 * @param mixed $body Parameter.
	 * @param mixed $query Parameter.
	 */
	public static function request( array $s, $method, $path, $body = null, $query = array() ) {
		if ( ! self::api_ready() ) {
			return array( null, 'API endpoint is not configured', 'not_configured', array() );
		}
		$args = array(
			'timeout'     => max( 1, (int) $s['cloud_timeout'] ),
			'redirection' => 0,
			'user-agent'  => 'AIS-FormGuard/' . AISFG_VERSION,
			'headers'     => array(
				'X-API-Key'    => $s['cloud_key'],
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
		);
		$url  = self::api_url() . $path;
		if ( ! empty( $query ) ) {
			$url = add_query_arg( $query, $url );
		}
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$res = ( 'GET' === $method ) ? wp_remote_get( $url, $args ) : wp_remote_post( $url, $args );
		if ( is_wp_error( $res ) ) {
			return array( null, $res->get_error_message(), 'network_error', array() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			$err_code = '';
			$err_msg  = 'HTTP ' . $code;
			$details  = array();
			if ( is_array( $data ) && isset( $data['error'] ) && is_array( $data['error'] ) ) {
				$err_code = isset( $data['error']['code'] ) ? (string) $data['error']['code'] : '';
				if ( ! empty( $data['error']['message'] ) ) {
					$err_msg = (string) $data['error']['message'];
				}
				if ( isset( $data['error']['details'] ) && is_array( $data['error']['details'] ) ) {
					$details = $data['error']['details'];
				}
			}
			if ( '' === $err_code ) {
				$err_code = 'http_error';
			}
			return array( null, $err_msg, $err_code, $details );
		}
		return array( $data, '', '', array() );
	}

	/**
	 * Evaluate.
	 *
	 * @param array $s Parameter.
	 * @param array $ctx Parameter.
	 */
	public static function evaluate( array $s, array $ctx ) {
		if ( self::unbound( $s ) ) {
			return null;
		}
		if ( '' !== self::key_error_state( $s ) ) {
			return null;
		}
		$current = AISFG_Settings::get();
		if ( empty( $current['cloud_enabled'] ) ) {
			return null;
		}
		if ( self::disable_if_period_ended( $s ) ) {
			return null;
		}
		$body                       = array(
			'request_id' => $ctx['request_id'],
			'site_url'   => home_url(),
			'form_id'    => (int) $ctx['form_id'],
			'ip_masked'  => (string) $ctx['ip_masked'],
			'signals'    => $ctx['signals'],
			'content'    => array( 'message' => self::mask_text( $ctx['text'] ) ),
		);
		list( $d, $err, $err_code ) = self::request( $s, 'POST', '/v1/evaluations', $body );
		unset( $err );
		if ( 'forbidden' === $err_code ) {
			self::mark_activation( $s, 'unbound' );
			return null;
		}
		if ( self::is_key_error_code( $err_code ) ) {
			self::record_key_error( $s, $err_code );
			return null;
		}
		if ( ! is_array( $d ) || ! isset( $d['decision'] ) || ! in_array( $d['decision'], array( 'pass', 'review', 'block' ), true ) ) {
			return null;
		}
		$reason = isset( $d['reason'] ) ? (string) $d['reason'] : '';
		if ( isset( $d['ai_status'] ) && ! self::reason_keeps_cloud_on( $reason ) && self::is_pause_state( $d['ai_status'] ) ) {
			self::mark_paused( $s, (string) $d['ai_status'] );
			self::auto_disable( $s, (string) $d['ai_status'], $reason );
			delete_transient( self::license_cache_key( $s ) );
		}
		$reasons = array();
		if ( isset( $d['reason_codes'] ) && is_array( $d['reason_codes'] ) ) {
			foreach ( $d['reason_codes'] as $c ) {
				if ( is_string( $c ) && preg_match( '/^[A-Z_]{1,40}$/', $c ) ) {
					$reasons[] = $c;
				}
			}
		}
		return array(
			'decision'  => $d['decision'],
			'reasons'   => $reasons,
			'score'     => isset( $d['score'] ) ? (int) $d['score'] : 0,
			'ai_status' => isset( $d['ai_status'] ) ? (string) $d['ai_status'] : '',
		);
	}

	/**
	 * License cache key.
	 *
	 * @param array $s Parameter.
	 */
	public static function license_cache_key( array $s ) {
		$raw = self::api_url() . "\0" . (string) $s['cloud_key'] . "\0" . home_url();
		return self::LICENSE_TRANSIENT . '_' . md5( $raw );
	}

	/**
	 * Cached license payload for this key and site. No HTTP.
	 *
	 * @param array $s Plugin settings.
	 * @return array|null
	 */
	public static function cached_license( array $s ) {
		$cached = get_transient( self::license_cache_key( $s ) );
		return is_array( $cached ) ? $cached : null;
	}

	/**
	 * Store license payload with a local fetched_at timestamp.
	 *
	 * @param array $s Plugin settings.
	 * @param array $d License payload.
	 */
	private static function store_license_cache( array $s, array $d ) {
		$d['fetched_at'] = time();
		set_transient( self::license_cache_key( $s ), $d, self::cache_ttl() );
	}

	/**
	 * Forget local key state without calling the sales-mail service.
	 *
	 * @param array $s Plugin settings that still contain the current key.
	 */
	public static function forget_local_key( array $s ) {
		self::clear_license_cache( $s );
		self::clear_period_recheck( $s );
		delete_option( self::ACTIVATION_OPTION );
		self::clear_key_error();
	}

	/**
	 * Delete period-recheck transients for this key (and any leftover prefix keys).
	 *
	 * @param array $s Plugin settings.
	 */
	public static function clear_period_recheck( array $s ) {
		delete_transient( 'aisfg_period_recheck_' . md5( self::scope( $s ) ) );
		global $wpdb;
		if ( ! isset( $wpdb ) || ! isset( $wpdb->options ) ) {
			return;
		}
		foreach ( array( '_transient_aisfg_period_recheck_', '_transient_timeout_aisfg_period_recheck_' ) as $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- delete period-recheck transients by prefix when clearing a key.
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
					$wpdb->esc_like( $prefix ) . '%'
				)
			);
		}
	}

	/**
	 * License.
	 *
	 * @param array $s Parameter.
	 * @param mixed $force Parameter.
	 */
	public static function license( array $s, $force = false ) {
		$key = self::license_cache_key( $s );
		if ( ! $force ) {
			$cached = get_transient( $key );
			if ( is_array( $cached ) && isset( $cached['site_id'] ) ) {
				self::remember( $s, $cached );
				return array( $cached, '', '' );
			}
		}
		list( $d, $err, $err_code ) = self::request(
			$s,
			'GET',
			'/v1/licenses/current',
			null,
			array( 'site_url' => home_url() )
		);
		if ( ! is_array( $d ) || empty( $d['site_id'] ) || ! isset( $d['ticket'] ) || ! is_array( $d['ticket'] ) ) {
			if ( 'forbidden' === $err_code ) {
				self::mark_activation( $s, 'unbound' );
			} elseif ( self::is_key_error_code( $err_code ) ) {
				self::record_key_error( $s, $err_code );
			}
			return array( null, $err ? $err : 'invalid license response', $err_code ? $err_code : 'invalid_response' );
		}
		self::clear_key_error();
		self::remember( $s, $d );
		self::store_license_cache( $s, $d );
		return array( $d, '', '' );
	}

	/**
	 * When settings are saved unchanged, WordPress skips update_option_ hooks.
	 * pre_update_option still runs, so consent-only save can activate.
	 *
	 * @param mixed $value     New settings.
	 * @param mixed $old_value Current settings.
	 * @return mixed
	 */
	public static function bind_on_unchanged_save( $value, $old_value ) {
		if ( $value !== $old_value || ! is_array( $value ) ) {
			return $value;
		}
		$s = wp_parse_args( $value, AISFG_Settings::defaults() );
		if ( empty( $s['cloud_enabled'] ) || '' === (string) $s['cloud_key'] ) {
			return $value;
		}
		if ( self::is_locally_bound( $s ) || ! self::posted_domain_consent() ) {
			return $value;
		}
		self::bind_or_refuse_on_save( $s );
		return $value;
	}

	/**
	 * Settings updated.
	 *
	 * @param mixed $old_value Parameter.
	 * @param mixed $new_value Parameter.
	 */
	public static function settings_updated( $old_value, $new_value ) {
		if ( self::$updating_settings || ! is_array( $old_value ) || ! is_array( $new_value ) ) {
			return;
		}
		$new_value = wp_parse_args( $new_value, AISFG_Settings::defaults() );
		if ( ! empty( $new_value['cloud_enabled'] ) ) {
			delete_option( 'aisfg_body_consent_notice' );
		}
		if ( is_array( get_option( self::AUTO_OFF_OPTION ) ) && '' === self::auto_off_state( $new_value ) ) {
			delete_option( self::AUTO_OFF_OPTION );
		}
		if ( is_array( get_option( self::KEY_ERROR_OPTION ) ) && '' === self::key_error_state( $new_value ) ) {
			self::clear_key_error();
		}
		if ( empty( $new_value['cloud_enabled'] ) ) {
			return;
		}
		if ( empty( $new_value['cloud_key'] ) ) {
			return;
		}
		$old_on  = ! empty( $old_value['cloud_enabled'] );
		$old_key = isset( $old_value['cloud_key'] ) ? (string) $old_value['cloud_key'] : '';
		if ( $old_on && $old_key === (string) $new_value['cloud_key'] && ( self::is_locally_bound( $new_value ) || ! self::posted_domain_consent() ) ) {
			return;
		}
		if ( ! self::api_ready() ) {
			self::force_disable();
			self::flash( false, '接続先が未設定のため有効にできません。' );
			return;
		}

		$was_off       = empty( $old_value['cloud_enabled'] );
		$locally_bound = self::is_locally_bound( $new_value );
		if ( $locally_bound ) {
			if ( ! $was_off ) {
				return;
			}
			self::apply_license_on_enable( $new_value );
			return;
		}

		self::bind_or_refuse_on_save( $new_value );
	}

	/**
	 * OFF→ON when this key is already bound locally: refresh licenses only.
	 *
	 * @param array $s Plugin settings.
	 */
	private static function apply_license_on_enable( array $s ) {
		list( $d, $err, $err_code ) = self::license( $s, true );
		self::finish_license_enable( $s, $d, $err, $err_code, true );
	}

	/**
	 * ON save when local bind state is unknown or unbound: probe licenses, then
	 * activate only if the key is not yet bound and the administrator consented.
	 *
	 * @param array $s Plugin settings.
	 */
	private static function bind_or_refuse_on_save( array $s ) {
		list( $d, $err, $err_code ) = self::license( $s, true );
		if ( is_array( $d ) ) {
			if ( self::domain_matches_site( isset( $d['bound_domain'] ) ? $d['bound_domain'] : '' ) ) {
				self::finish_license_enable( $s, $d, '', '', false );
				return;
			}
			if ( self::posted_domain_consent() ) {
				self::activate_then_refresh( $s );
				return;
			}
			self::force_disable();
			self::flash( false, self::CONSENT_REQUIRED_NOTICE );
			return;
		}
		if ( 'forbidden' === $err_code ) {
			if ( self::posted_domain_consent() ) {
				self::activate_then_refresh( $s );
				return;
			}
			self::force_disable();
			self::flash( false, self::CONSENT_REQUIRED_NOTICE );
			return;
		}
		self::finish_license_enable( $s, null, $err, $err_code, true );
	}

	/**
	 * Apply the licenses/current result after enable or probe.
	 *
	 * @param array      $s                       Plugin settings.
	 * @param array|null $d                       License payload.
	 * @param string     $err                     Error message.
	 * @param string     $err_code                Error code.
	 * @param bool       $disable_on_client_error Whether to turn off on client errors.
	 */
	private static function finish_license_enable( array $s, $d, $err, $err_code, $disable_on_client_error ) {
		unset( $s );
		$client_errors = array( 'invalid_api_key', 'domain_mismatch', 'not_found', 'invalid_request', 'invalid_response' );
		if ( ! is_array( $d ) && ! in_array( $err_code, $client_errors, true ) ) {
			self::flash( false, '契約情報を確認できませんでしたが、営業メール判定は ON のまま保存しました（' . $err . '）。' );
			return;
		}

		$ticket = ( is_array( $d ) && isset( $d['ticket'] ) && is_array( $d['ticket'] ) ) ? $d['ticket'] : array();
		$state  = isset( $ticket['state'] ) ? (string) $ticket['state'] : '';
		$reason = isset( $ticket['reason'] ) ? (string) $ticket['reason'] : '';
		if ( self::reason_keeps_cloud_on( $reason ) ) {
			delete_option( self::AUTO_OFF_OPTION );
			self::flash( true, self::format_license_summary( $d ) );
			return;
		}
		if ( self::is_pause_state( $state ) ) {
			self::flash( false, self::pause_save_message( $ticket ) );
			return;
		}
		if ( in_array( $err_code, $client_errors, true ) ) {
			if ( $disable_on_client_error ) {
				self::force_disable();
			}
			self::flash( false, self::enable_error_message( $err_code ) );
			return;
		}
		delete_option( self::AUTO_OFF_OPTION );
	}

	/**
	 * POST activations, then refresh licenses/current. On failure keep cloud off.
	 *
	 * @param array $s Plugin settings.
	 */
	private static function activate_then_refresh( array $s ) {
		list( $ok, $message ) = self::test( $s );
		if ( ! $ok ) {
			self::force_disable();
			self::flash( false, $message );
			return;
		}
		list( $d, $err, $err_code ) = self::license( $s, true );
		if ( is_array( $d ) ) {
			$ticket = isset( $d['ticket'] ) && is_array( $d['ticket'] ) ? $d['ticket'] : array();
			$state  = isset( $ticket['state'] ) ? (string) $ticket['state'] : '';
			$reason = isset( $ticket['reason'] ) ? (string) $ticket['reason'] : '';
			if ( self::reason_keeps_cloud_on( $reason ) ) {
				delete_option( self::AUTO_OFF_OPTION );
				self::flash( true, self::format_license_summary( $d ) );
				return;
			}
			if ( self::is_pause_state( $state ) ) {
				self::auto_disable( $s, $state, $reason );
				self::flash( false, self::pause_save_message( $ticket ) );
				return;
			}
			delete_option( self::AUTO_OFF_OPTION );
			self::flash( true, self::format_license_summary( $d ) );
			return;
		}
		self::flash( false, '契約情報を確認できませんでしたが、営業メール判定は ON のまま保存しました（' . $err . '）。' );
		unset( $err_code );
	}

	/**
	 * Whether the settings form posted domain-bind consent.
	 *
	 * @return bool
	 */
	private static function posted_domain_consent() {
		// Settings API verifies the options nonce before update_option.
		$confirm = isset( $_POST['aisfg_domain_confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['aisfg_domain_confirm'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return '1' === $confirm;
	}

	/**
	 * Store a cloud-settings flash for the current user.
	 *
	 * @param bool   $ok      Success.
	 * @param string $message Message.
	 */
	private static function flash( $ok, $message ) {
		set_transient(
			'aisfg_cloudtest_' . get_current_user_id(),
			array( (bool) $ok, (string) $message ),
			600
		);
	}

	/**
	 * Flash text when a save sees expired or inactive. Known reasons use the
	 * prepared sentence. Missing or unknown reasons keep the generic sentence.
	 *
	 * @param array $ticket Ticket payload.
	 * @return string
	 */
	private static function pause_save_message( array $ticket ) {
		$reason = isset( $ticket['reason'] ) ? (string) $ticket['reason'] : '';
		$text   = self::auto_off_reason_text( $reason );
		if ( '' !== $text ) {
			return $text;
		}
		return '有効な契約がないため営業メール判定を OFF に戻しました。プラン購入、または製品ページ（' . self::product_page_url() . '）をご確認ください。';
	}

	/**
	 * User-facing message for a licenses / activations client error on save.
	 *
	 * @param string $err_code Error code.
	 * @return string
	 */
	private static function enable_error_message( $err_code ) {
		$messages = array(
			'invalid_api_key'  => self::key_error_notice( 'invalid_api_key' ),
			'domain_mismatch'  => self::DOMAIN_IN_USE_NOTICE,
			'not_found'        => '契約情報が見つかりませんでした。営業メール判定を OFF に戻しました。',
			'invalid_request'  => 'リクエストの内容が正しくありません。営業メール判定を OFF に戻しました。',
			'invalid_response' => '契約情報の返事を読み取れませんでした。営業メール判定を OFF に戻しました。',
		);
		return isset( $messages[ $err_code ] ) ? $messages[ $err_code ] : '営業メール判定を OFF に戻しました。';
	}

	/**
	 * Clear license cache.
	 *
	 * @param mixed $s Parameter.
	 */
	public static function clear_license_cache( $s = null ) {
		if ( is_array( $s ) ) {
			delete_transient( self::license_cache_key( $s ) );
		}
		delete_transient( self::LICENSE_TRANSIENT );
	}

	/**
	 * Test.
	 *
	 * @param array $s Parameter.
	 */
	public static function test( array $s ) {
		if ( '' === $s['cloud_key'] ) {
			return array( false, 'API キーが未入力です。' );
		}
		global $wp_version;
		list( $d, $err, $err_code ) = self::request(
			$s,
			'POST',
			'/v1/sites/activations',
			array(
				'site_url'       => home_url(),
				'plugin_version' => AISFG_VERSION,
				'wp_version'     => isset( $wp_version ) ? $wp_version : '',
			)
		);
		if ( 'domain_mismatch' === $err_code ) {
			return array( false, self::DOMAIN_IN_USE_NOTICE );
		}
		if ( 'invalid_api_key' === $err_code ) {
			return array( false, self::key_error_notice( 'invalid_api_key' ) );
		}
		if ( ! is_array( $d ) || empty( $d['site_id'] ) ) {
			return array(
				false,
				'接続できませんでした（' . $err . '）。API キーを確認してください。サーバー側の設定や、お使いのサーバーの外向き通信（HTTPS）の制限が原因の場合もあります。',
			);
		}
		self::clear_license_cache( $s );
		self::clear_key_error();
		self::remember( $s, $d );
		self::store_license_cache( $s, $d );
		return array( true, self::format_license_summary( $d ) );
	}

	/**
	 * Format a unix timestamp in JST for display.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string Empty when timestamp is not positive.
	 */
	public static function format_jst( $timestamp ) {
		$ts = (int) $timestamp;
		if ( $ts <= 0 ) {
			return '';
		}
		return wp_date( 'Y年n月j日 H:i', $ts, new DateTimeZone( 'Asia/Tokyo' ) ) . ' JST';
	}

	/**
	 * Date only, in JST.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	public static function format_jst_date( $timestamp ) {
		$ts = (int) $timestamp;
		if ( $ts <= 0 ) {
			return '';
		}
		return wp_date( 'Y年m月d日', $ts, new DateTimeZone( 'Asia/Tokyo' ) );
	}

	/**
	 * Human-readable ticket state.
	 *
	 * @param string $state Ticket state.
	 * @return string
	 */
	public static function ticket_state_label( $state ) {
		$labels = array(
			'active'           => '有効',
			'exhausted'        => '回数切れ',
			'expired'          => '期限切れ',
			'inactive'         => '無効／未購入',
			'unbound'          => '未有効化',
			'site_stopped'     => '停止',
			'customer_stopped' => '停止',
		);
		$state  = (string) $state;
		return isset( $labels[ $state ] ) ? $labels[ $state ] : $state;
	}

	/**
	 * Format license summary.
	 *
	 * @param array $d Parameter.
	 */
	public static function format_license_summary( array $d ) {
		$bound   = isset( $d['bound_domain'] ) ? (string) $d['bound_domain'] : '';
		$ticket  = isset( $d['ticket'] ) && is_array( $d['ticket'] ) ? $d['ticket'] : array();
		$state   = isset( $ticket['state'] ) ? (string) $ticket['state'] : 'inactive';
		$remain  = isset( $ticket['remaining'] ) ? (int) $ticket['remaining'] : 0;
		$limit   = isset( $ticket['limit'] ) ? (int) $ticket['limit'] : 0;
		$end     = isset( $ticket['period_end'] ) ? (int) $ticket['period_end'] : 0;
		$end_jst = $end > 0 ? self::format_jst( $end ) : '—';
		$plan    = '';
		if ( ! empty( $ticket['plan_label'] ) ) {
			$plan = (string) $ticket['plan_label'];
		} elseif ( ! empty( $ticket['plan'] ) ) {
			$plan = (string) $ticket['plan'];
		}
		if ( in_array( $state, array( 'expired', 'inactive' ), true ) ) {
			$ai = 'クラウド判定：停止中（無料のローカル防御のみ）';
		} else {
			$ai = ! empty( $d['llm_available'] ) ? 'AI 判定：利用できます' : 'AI 判定：利用できません（辞書ルールのみ）';
		}
		$state_label = self::ticket_reason_label( $ticket );
		$parts       = array(
			sprintf( 'サイト ID：%s', isset( $d['site_id'] ) ? $d['site_id'] : '' ),
			sprintf( '固定ドメイン：%s', $bound ? $bound : '（未固定）' ),
		);
		if ( '' !== $plan ) {
			$parts[] = sprintf( '%s（%s）', $plan, $state_label );
		} else {
			$parts[] = $state_label;
		}
		$parts[]     = sprintf( '残り %d 回 / 上限 %d 回', $remain, $limit );
		$basis       = isset( $ticket['period_basis'] ) ? (string) $ticket['period_basis'] : '';
		$basis_label = '';
		if ( 'fixed' === $basis ) {
			$basis_label = '（開始日指定）';
		} elseif ( 'activation' === $basis ) {
			$basis_label = '（利用開始日）';
		}
		$parts[] = sprintf( '有効期限：%s%s', $end_jst, $basis_label );
		$parts[] = $ai;
		$notice  = self::ticket_notice( $ticket );
		if ( '' !== $notice ) {
			$parts[] = $notice;
		}
		$summary = implode( ' ／ ', $parts );

		$next = isset( $ticket['next'] ) && is_array( $ticket['next'] ) ? $ticket['next'] : array();
		if ( isset( $next['limit'] ) ) {
			$nplan = '';
			if ( ! empty( $next['plan_label'] ) ) {
				$nplan = (string) $next['plan_label'];
			} elseif ( ! empty( $next['plan'] ) ) {
				$nplan = (string) $next['plan'];
			}
			$nstart = 0;
			if ( ! empty( $next['starts_at'] ) ) {
				$nstart = (int) $next['starts_at'];
			} elseif ( ! empty( $next['period_start'] ) ) {
				$nstart = (int) $next['period_start'];
			}
			$nstr    = $nstart > 0 ? self::format_jst( $nstart ) : '—';
			$ntotal  = isset( $ticket['next_total'] ) ? (int) $ticket['next_total'] : 0;
			$summary = $summary . sprintf(
				' ／ 次の期間：%s（%d回）%s から。繰り越しを含む合計の見込み %d回（今の期限までに使った分だけ減ります）',
				$nplan ? $nplan : '—',
				(int) $next['limit'],
				$nstr,
				$ntotal
			);
		}
		return $summary;
	}
}
