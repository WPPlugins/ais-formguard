<?php
/**
 * Admin screens and handlers for AIS FormGuard.
 *
 * @package AIS_FormGuard
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * 管理画面：初回は「かんたんセットアップ（3ステップ）」、完了後は「ダッシュボード」。
 */
class AISFG_Admin {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy_content' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_notices', array( __CLASS__, 'consent_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( AISFG_DIR . 'ais-formguard.php' ), array( __CLASS__, 'plugin_action_links' ) );
		foreach ( array( 'save_level', 'finish', 'set_mode', 'selftest', 'test_report', 'reset_wizard', 'cloud_license_refresh', 'dismiss_upsell', 'unban', 'unban_all', 'delete_cloud_key' ) as $a ) {
			add_action( 'admin_post_aisfg_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
	}

	/**
	 * Add a Settings link before Deactivate on the plugins list.
	 *
	 * @param array $links Plugin action links.
	 * @return array
	 */
	public static function plugin_action_links( $links ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return $links;
		}
		$url  = admin_url( 'admin.php?page=' . AISFG_SLUG );
		$item = '<a href="' . esc_url( $url ) . '">設定</a>';
		array_unshift( $links, $item );
		return $links;
	}

	/**
	 * Register the admin menu.
	 */
	public static function menu() {
		add_menu_page( 'AIS FormGuard', 'AIS FormGuard', 'manage_options', AISFG_SLUG, array( __CLASS__, 'render' ), 'dashicons-shield', 80 );
	}

	/**
	 * Register settings.
	 */
	public static function register() {
		register_setting(
			'aisfg_group',
			AISFG_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'AISFG_Settings', 'sanitize' ),
				'default'           => AISFG_Settings::defaults(),
			)
		);
	}

	/**
	 * Show admin notices (plugins list and this plugin's screen only).
	 */
	public static function notice() {
		if ( defined( 'WPCF7_VERSION' ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return;
		}
		$on_plugins = ( 'plugins' === $screen->id );
		$on_aisfg   = ( isset( $screen->id ) && false !== strpos( $screen->id, AISFG_SLUG ) );
		if ( ! $on_plugins && ! $on_aisfg ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>AIS FormGuard: Contact Form 7 が有効になっていないため、スパム対策は動作していません。</p></div>';
	}

	/**
	 * One-time notice after 1.0.0 body-consent migration. Independent of CF7.
	 */
	public static function consent_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! get_option( 'aisfg_body_consent_notice' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! isset( $screen->id ) ) {
			return;
		}
		$on_plugins = ( 'plugins' === $screen->id );
		$on_aisfg   = ( false !== strpos( $screen->id, AISFG_SLUG ) );
		if ( ! $on_plugins && ! $on_aisfg ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html( '営業メール判定を使うと、問い合わせ本文（メールアドレス・電話番号は伏せ字）を判定に使います。このため営業メール判定をいったん OFF にしました。内容をご確認のうえ、もう一度『営業メール判定を使う』を ON にしてください。' ) . '</p></div>';
		delete_option( 'aisfg_body_consent_notice' );
	}

	/**
	 * Register suggested privacy policy text.
	 */
	public static function privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = '<p>AIS FormGuard は Contact Form 7 のスパム対策のために、次の情報をこのサイト上に保存します。</p>'
			. '<ul>'
			. '<li>検知ログ（時刻、フォーム ID、判定結果、理由コード、件数、末尾を伏せた訪問者 IP）。問い合わせ本文は保存しません。</li>'
			. '<li>自動ブロック中の接続元(IP)（理由、回数、有効期限）。</li>'
			. '<li>短期間のカウンタ（WordPress の transient）とプラグイン設定。クラウド連携を使う場合は API キーも設定に含まれます。</li>'
			. '</ul>'
			. '<p>任意のクラウド連携（営業メール判定）を有効にした場合のみ、営業メール判定サービスへ判定用データを送信します。連携がオンのときは、問い合わせ本文をメールアドレスと電話番号を伏せ字にして送ります。詳細はプラグインの readme（External services）を参照してください。判定に使った本文は営業メール判定サービスに永続保存しません。</p>';
		wp_add_privacy_policy_content( 'AIS FormGuard', $content );
	}

	/**
	 * Enqueue admin CSS on this plugin's screen only.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public static function enqueue_assets( $hook_suffix ) {
		if ( 'toplevel_page_' . AISFG_SLUG !== $hook_suffix ) {
			return;
		}
		$handle = 'aisfg-admin';
		wp_register_style( $handle, false, array(), AISFG_VERSION );
		wp_enqueue_style( $handle );
		wp_add_inline_style( $handle, self::admin_css() );
		wp_register_script( $handle, false, array(), AISFG_VERSION, true );
		wp_enqueue_script( $handle );
		wp_add_inline_script( $handle, self::admin_js() );
	}

	/**
	 * Admin screen behaviour: select-on-click for read-only textareas,
	 * confirm dialogs for destructive buttons, and level presets.
	 * Keep the domain-bind consent row as PHP rendered it.
	 * Typing a key never shows or hides it.
	 *
	 * @return string
	 */
	private static function admin_js() {
		return '(function(){document.querySelectorAll("textarea[data-aisfg-select]").forEach(function(t){t.addEventListener("click",function(){t.select();});});document.querySelectorAll("[data-aisfg-confirm]").forEach(function(b){b.addEventListener("click",function(e){if(!window.confirm(b.getAttribute("data-aisfg-confirm"))){e.preventDefault();}});});var radios=document.querySelectorAll("input[name=\\"aisfg_settings[level]\\"]");if(!radios.length){return;}var keys=["min_seconds","rate_limit","rate_window_min","max_urls","dup_ttl_min"];function apply(r){keys.forEach(function(k){var el=document.getElementById("aisfg_"+k);var v=r.getAttribute("data-"+k);if(el&&v!==null){el.value=v;}});}radios.forEach(function(r){r.addEventListener("change",function(){apply(r);});});}());';
	}

	/**
	 * Admin CSS rules.
	 *
	 * @return string
	 */
	private static function admin_css() {
		return '.aisfg .aisfg-sub{font-size:13px;font-weight:400;color:#646970;margin-left:8px}'
			. '.aisfg .card{max-width:760px;padding:16px 20px;margin-top:16px}'
			. '.aisfg .card h2{margin-top:0}'
			. '.aisfg .steps{display:flex;gap:8px;margin:16px 0;flex-wrap:wrap}'
			. '.aisfg .steps span{padding:6px 12px;border-radius:16px;background:#f0f0f1;color:#50575e}'
			. '.aisfg .steps span.on{background:#2271b1;color:#fff;font-weight:600}'
			. '.aisfg .chk{margin:10px 0;padding:10px 12px;border-left:4px solid #ccc;background:#fff}'
			. '.aisfg .chk.ok{border-color:#00a32a}.aisfg .chk.warn{border-color:#dba617}.aisfg .chk.ng{border-color:#d63638}'
			. '.aisfg .chk b{display:block}'
			. '.aisfg .nums{display:flex;gap:12px;flex-wrap:wrap;margin:0}'
			. '.aisfg .num{flex:1;min-width:150px;background:#fff;border:1px solid #dcdcde;padding:12px 16px}'
			. '.aisfg .num b{display:block;font-size:26px;line-height:1.2}'
			. '.aisfg .lv{display:block;margin:10px 0;padding:10px 12px;border:1px solid #dcdcde;background:#fff}'
			. '.aisfg .lv small{display:block;color:#646970;margin-left:24px}'
			. '.aisfg .bar{display:inline-block;height:10px;vertical-align:middle;margin-right:2px}'
			. '.aisfg table.widefat{max-width:100%}'
			. '.aisfg .postbox{margin-top:16px;max-width:100%;min-width:0}'
			. '.aisfg .postbox-header h2{margin:0;padding:8px 12px;font-size:14px;line-height:1.4}'
			. '.aisfg .postbox .inside{margin:0;padding:12px 12px 16px}'
			. '.aisfg .postbox.aisfg-mode-monitor{box-shadow:inset 4px 0 0 #dba617}'
			. '.aisfg .postbox.aisfg-mode-enforce{box-shadow:inset 4px 0 0 #00a32a}'
			. '.aisfg .postbox .inside ul{margin:0.5em 0;padding-left:1.4em;list-style:disc}'
			. '.aisfg .postbox .inside li{margin:0.25em 0}'
			. '@media screen and (max-width:782px){.aisfg .postbox{margin-left:0;margin-right:0}}';
	}

	/* ================= 操作の受け口（admin-post） ================= */
	/**
	 * Capability and nonce check.
	 */
	private static function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( '権限がありません。' );
		}
		check_admin_referer( 'aisfg_action' );
	}

	/**
	 * Redirect back to the settings page.
	 *
	 * @param array $args Parameter.
	 */
	private static function back( array $args = array() ) {
		if ( ! isset( $args['aisfg_step'] ) && ! isset( $args['tab'] ) ) {
			$tab     = isset( $_POST['aisfg_tab'] ) ? sanitize_key( wp_unslash( $_POST['aisfg_tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- nonce verified in guard() before back().
			$allowed = array_keys( self::allowed_tabs() );
			if ( in_array( $tab, $allowed, true ) ) {
				$args['tab'] = $tab;
			}
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . AISFG_SLUG ) ) );
		exit;
	}

	/**
	 * Merge and save settings.
	 *
	 * @param array $changes Parameter.
	 */
	private static function save( array $changes ) {
		update_option( AISFG_Settings::OPTION, array_merge( AISFG_Settings::get(), $changes ) );
	}

	/**
	 * Handle save level.
	 */
	public static function handle_save_level() {
		self::guard();
		$level = isset( $_POST['level'] ) ? sanitize_key( wp_unslash( $_POST['level'] ) ) : 'standard'; // phpcs:ignore WordPress.Security.NonceVerification -- nonce verified in guard().
		AISFG_Settings::apply_level( $level );
		self::save(
			array(
				'report_enabled' => empty( $_POST['report_enabled'] ) ? 0 : 1, // phpcs:ignore WordPress.Security.NonceVerification -- nonce verified in guard().
				'report_email'   => isset( $_POST['report_email'] ) ? sanitize_email( wp_unslash( $_POST['report_email'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification -- nonce verified in guard().
			)
		);
		self::back( array( 'aisfg_step' => 3 ) );
	}

	/**
	 * Handle finish.
	 */
	public static function handle_finish() {
		self::guard();
		self::save(
			array(
				'setup_done' => 1,
				'mode'       => 'monitor',
				'started_at' => time(),
			)
		);
		self::back( array( 'aisfg_msg' => 'finished' ) );
	}

	/**
	 * Handle set mode.
	 */
	public static function handle_set_mode() {
		self::guard();
		$mode_raw = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- nonce verified in guard().
		$mode     = ( 'enforce' === $mode_raw ) ? 'enforce' : 'monitor';
		self::save( array( 'mode' => $mode ) );
		self::back( array( 'aisfg_msg' => 'enforce' === $mode ? 'enforced' : 'monitored' ) );
	}

	/**
	 * Handle selftest.
	 */
	public static function handle_selftest() {
		self::guard();
		set_transient( 'aisfg_selftest_' . get_current_user_id(), AISFG_Env::selftest(), 600 );
		self::back( array( 'aisfg_step' => 3 ) );
	}

	/**
	 * Handle test report.
	 */
	public static function handle_test_report() {
		self::guard();
		self::back( array( 'aisfg_msg' => AISFG_Report::send_weekly( true ) ? 'report_sent' : 'report_failed' ) );
	}

	/**
	 * Handle cloud license refresh.
	 */
	public static function handle_cloud_license_refresh() {
		self::guard();
		$s = AISFG_Settings::get();
		if ( ! AISFG_Cloud::configured( $s ) ) {
			set_transient(
				'aisfg_cloudtest_' . get_current_user_id(),
				array( false, '『営業メール判定を使う』を ON にして保存してから実行してください。' ),
				600
			);
			self::back();
		}
		$was_auto_off = '' !== AISFG_Cloud::auto_off_state( $s );
		AISFG_Cloud::clear_license_cache( $s );
		list( $d, $err, $err_code ) = AISFG_Cloud::license( $s, true );
		if ( in_array( $err_code, array( 'invalid_api_key', 'domain_mismatch' ), true ) ) {
			set_transient(
				'aisfg_cloudtest_' . get_current_user_id(),
				array( false, AISFG_Cloud::key_error_notice( $err_code ) ),
				600
			);
		} elseif ( 'forbidden' === $err_code || ( is_array( $d ) && isset( $d['ticket']['state'] ) && 'unbound' === $d['ticket']['state'] ) ) {
			set_transient(
				'aisfg_cloudtest_' . get_current_user_id(),
				array( false, AISFG_Cloud::UNBOUND_NOTICE ),
				600
			);
		} elseif ( ! is_array( $d ) ) {
			set_transient(
				'aisfg_cloudtest_' . get_current_user_id(),
				array( false, '契約情報を取得できませんでした（' . $err . '）。' ),
				600
			);
		} else {
			$state   = isset( $d['ticket']['state'] ) ? (string) $d['ticket']['state'] : '';
			$resumed = 'active' === $state && $was_auto_off && AISFG_Cloud::resume( true );
			set_transient(
				'aisfg_cloudtest_' . get_current_user_id(),
				array( true, ( $resumed ? '営業メール判定を ON にしました。' : '' ) . AISFG_Cloud::format_license_summary( $d ) ),
				600
			);
		}
		self::back();
	}


	/**
	 * Handle dismiss upsell.
	 */
	public static function handle_dismiss_upsell() {
		self::guard();
		update_user_meta( get_current_user_id(), 'aisfg_upsell_dismissed', 1 );
		self::back();
	}

	/**
	 * Handle unban.
	 */
	public static function handle_unban() {
		self::guard();
		$ip = isset( $_POST['ip'] ) ? AISFG_Ban::normalize( sanitize_text_field( wp_unslash( $_POST['ip'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- nonce verified in guard().
		if ( '' !== $ip ) {
			AISFG_Ban::unban( $ip );
		}
		self::back( array( 'aisfg_msg' => 'unbanned' ) );
	}

	/**
	 * Handle unban all.
	 */
	public static function handle_unban_all() {
		self::guard();
		AISFG_Ban::unban_all();
		self::back( array( 'aisfg_msg' => 'unbanned' ) );
	}

	/**
	 * Handle reset wizard.
	 */
	public static function handle_reset_wizard() {
		self::guard();
		self::save( array( 'setup_done' => 0 ) );
		self::back( array( 'aisfg_step' => 1 ) );
	}

	/**
	 * Remove the stored API key locally. Does not call the sales-mail service.
	 */
	public static function handle_delete_cloud_key() {
		self::guard();
		$s = AISFG_Settings::get();
		AISFG_Cloud::forget_local_key( $s );
		self::save(
			array(
				'cloud_key'       => '',
				'cloud_key_clear' => 1,
				'cloud_enabled'   => 0,
			)
		);
		self::back(
			array(
				'aisfg_msg' => 'key_deleted',
				'tab'       => 'cloud',
			)
		);
	}

	/* ================= 表示の共通部品 ================= */
	/**
	 * Form open.
	 *
	 * @param mixed $action Parameter.
	 */
	private static function form_open( $action ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
		echo '<input type="hidden" name="action" value="aisfg_' . esc_attr( $action ) . '">';
		echo '<input type="hidden" name="aisfg_tab" value="' . esc_attr( self::current_tab() ) . '">';
		wp_nonce_field( 'aisfg_action' );
	}

	/**
	 * Print flash messages.
	 */
	private static function messages() {
		$map = array(
			'finished'      => array( 'updated', 'セットアップが完了しました。まずは「見守りモード」で、しばらく様子を見ましょう。' ),
			'enforced'      => array( 'updated', '防御モードに切り替えました。迷惑と思われる送信は、メールが送られなくなります。' ),
			'monitored'     => array( 'updated', '見守りモードに戻しました。すべての送信がこれまでどおり届きます。' ),
			'report_sent'   => array( 'updated', 'テストメールを送信しました。届かない場合は迷惑メールフォルダもご確認ください。' ),
			'report_failed' => array( 'error', 'メールを送信できませんでした。宛先のメールアドレスをご確認ください。' ),
			'unbanned'      => array( 'updated', '自動ブロックを解除しました。' ),
			'key_deleted'   => array( 'updated', 'API キーを削除しました。営業メール判定は OFF です。' ),
		);
		$key = isset( $_GET['aisfg_msg'] ) ? sanitize_key( wp_unslash( $_GET['aisfg_msg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- flash message key from our own redirect.
		if ( isset( $map[ $key ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', 'error' === $map[ $key ][0] ? 'error' : 'success', esc_html( $map[ $key ][1] ) );
		}
	}

	/* ================= 画面 ================= */
	/**
	 * Render the admin page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s    = AISFG_Settings::get();
		$step = isset( $_GET['aisfg_step'] ) ? absint( sanitize_key( wp_unslash( $_GET['aisfg_step'] ) ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification -- wizard step from our own redirect; capability already checked.

		echo '<div class="wrap aisfg">';
		echo '<h1>AIS FormGuard<span class="aisfg-sub">問い合わせフォームのスパム対策</span></h1>';
		self::messages();
		settings_errors();

		if ( empty( $s['setup_done'] ) || $step > 0 ) {
			self::render_wizard( max( 1, min( 3, $step ) ), $s );
		} else {
			self::render_dashboard( $s );
		}
		echo '</div>';
	}

	/**
	 * Allowed dashboard tabs and their labels.
	 *
	 * @return array<string,string>
	 */
	private static function allowed_tabs() {
		return array(
			'overview' => '概要',
			'settings' => '設定',
			'cloud'    => '営業メール判定（有料）',
			'help'     => '困ったとき',
		);
	}

	/**
	 * Current dashboard tab from the URL.
	 *
	 * @return string
	 */
	private static function current_tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification -- tab selector from our own links; capability already checked.
		return isset( self::allowed_tabs()[ $tab ] ) ? $tab : 'overview';
	}

	/**
	 * Settings page URL for a tab.
	 *
	 * @param string $tab Tab key.
	 * @return string
	 */
	private static function tab_url( $tab ) {
		return admin_url( 'admin.php?page=' . AISFG_SLUG . '&tab=' . $tab );
	}

	/**
	 * Print WordPress nav tabs.
	 *
	 * @param string $current Current tab key.
	 */
	private static function render_tabs( $current ) {
		echo '<nav class="nav-tab-wrapper wp-clearfix">';
		foreach ( self::allowed_tabs() as $key => $label ) {
			printf(
				'<a href="%s" class="%s">%s</a>',
				esc_url( self::tab_url( $key ) ),
				esc_attr( 'nav-tab' . ( $key === $current ? ' nav-tab-active' : '' ) ),
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * Open a static postbox (no drag / no collapse).
	 *
	 * @param string $title       Box heading.
	 * @param string $extra_class Optional extra class for the box.
	 */
	private static function postbox_open( $title, $extra_class = '' ) {
		$class = 'postbox';
		if ( '' !== $extra_class ) {
			$class .= ' ' . $extra_class;
		}
		echo '<div class="' . esc_attr( $class ) . '">';
		echo '<div class="postbox-header"><h2>' . esc_html( $title ) . '</h2></div>';
		echo '<div class="inside">';
	}

	/**
	 * Close a postbox.
	 */
	private static function postbox_close() {
		echo '</div></div>';
	}

	/**
	 * Render stepper.
	 *
	 * @param mixed $step Parameter.
	 */
	private static function render_stepper( $step ) {
		$labels = array(
			1 => '① 環境チェック',
			2 => '② 保護レベル',
			3 => '③ 動作確認',
		);
		echo '<div class="steps">';
		foreach ( $labels as $n => $l ) {
			printf( '<span class="%s">%s</span>', $n === $step ? 'on' : '', esc_html( $l ) );
		}
		echo '</div>';
	}

	/**
	 * Render wizard.
	 *
	 * @param mixed $step Parameter.
	 * @param mixed $s Parameter.
	 */
	private static function render_wizard( $step, $s ) {
		echo '<div class="card"><h2>かんたんセットアップ</h2>';
		echo '<p>3つのステップで完了します（所要時間の目安：3〜5分）。専門的な設定は必要ありません。</p>';
		self::render_stepper( $step );

		if ( 1 === $step ) {
			$has_ng = false;
			foreach ( AISFG_Env::checks() as $c ) {
				if ( 'ng' === $c[0] ) {
					$has_ng = true;
				}
				printf(
					'<div class="chk %1$s"><b>%2$s %3$s</b>',
					esc_attr( $c[0] ),
					esc_html(
						array(
							'ok'   => '✔',
							'warn' => '△',
							'ng'   => '✖',
						)[ $c[0] ]
					),
					esc_html( $c[1] )
				);
				self::print_env_check_body( $c[2] );
				echo '</div>';
			}
			if ( $has_ng ) {
				echo '<p><strong>✖ の項目を直してから、このページを再読み込みしてください。</strong></p>';
			} else {
				echo '<p><a class="button button-primary button-large" href="' . esc_url( add_query_arg( 'aisfg_step', 2, admin_url( 'admin.php?page=' . AISFG_SLUG ) ) ) . '">次へ：保護レベルを選ぶ</a></p>';
			}
		}

		if ( 2 === $step ) {
			self::form_open( 'save_level' );
			echo '<p>迷惑な送信をどのくらい厳しく見分けるかを選びます。迷ったら「標準」のままで大丈夫です。後から変えられます。</p>';
			$cur = ( 'custom' === $s['level'] ) ? 'standard' : $s['level'];
			foreach ( AISFG_Settings::presets() as $key => $p ) {
				printf(
					'<label class="lv"><input type="radio" name="level" value="%1$s" %2$s> <strong>%3$s</strong><small>%4$s</small></label>',
					esc_attr( $key ),
					checked( $cur, $key, false ),
					esc_html( $p['label'] ),
					esc_html( $p['desc'] )
				);
			}
			echo '<h3>週に1回のレポートメール</h3>';
			echo '<p>先週の状況（受付件数・迷惑と思われる送信の件数）をメールでお知らせします。</p>';
			printf( '<p><label><input type="checkbox" name="report_enabled" value="1" %s> レポートメールを受け取る</label></p>', checked( ! empty( $s['report_enabled'] ), true, false ) );
			printf(
				'<p><label>送り先：<input type="email" name="report_email" value="%1$s" placeholder="%2$s" class="regular-text"></label><br><small>空欄の場合は、サイトの管理者メールアドレス（%2$s）に送ります。</small></p>',
				esc_attr( $s['report_email'] ),
				esc_attr( get_option( 'admin_email' ) )
			);
			echo '<p><button class="button button-primary button-large" type="submit">保存して次へ</button></p></form>';
		}

		if ( 3 === $step ) {
			echo '<p>問題無く動くかを確認します。</p>';
			echo '<h3>A. 自動テスト</h3>';
			echo '<p class="description">確認情報（トークン）は、フォームに隠して付ける署名です。偽物の送信や、ページを開いてすぐの送信を見分けます。</p>';
			self::form_open( 'selftest' );
			echo '<button class="button" type="submit">動作テストを実行する</button></form>';
			$res = get_transient( 'aisfg_selftest_' . get_current_user_id() );
			if ( is_array( $res ) ) {
				foreach ( $res as $r ) {
					printf( '<div class="chk %s"><b>%s %s</b>%s</div>', $r[0] ? 'ok' : 'ng', $r[0] ? '✔' : '✖', esc_html( $r[1] ), esc_html( $r[2] ) );
				}
			}

			echo '<h3>B. 実際にフォームから送ってみる（おすすめ）</h3>';
			echo '<p>フォームのあるページを開き、<strong>10秒ほど待ってから</strong>、ご自身のメールアドレスでテスト送信してみてください。</p>';
			$pages = AISFG_Env::form_pages();
			if ( $pages ) {
				echo '<ul>';
				foreach ( $pages as $p ) {
					printf( '<li><a href="%s" target="_blank" rel="noopener">%s</a>（新しいタブで開きます）</li>', esc_url( $p['url'] ), esc_html( $p['title'] ) );
				}
				echo '</ul>';
			} else {
				echo '<p>フォームを設置しているページが見つかりませんでした。お手持ちのお問い合わせページを開いてください。</p>';
			}
			echo '<p>送信後にこのページを再読み込みすると、下に記録が表示されます。</p>';
			$rows = AISFG_Report::recent_all( 3 );
			if ( $rows ) {
				echo '<table class="widefat striped"><thead><tr><th>日時</th><th>結果</th></tr></thead><tbody>';
				foreach ( $rows as $r ) {
					printf( '<tr><td>%s</td><td>%s</td></tr>', esc_html( get_date_from_gmt( $r->created_at, 'n/j H:i' ) ), esc_html( self::decision_label( $r->decision ) ) );
				}
				echo '</tbody></table>';
			} else {
				echo '<p><em>まだ記録はありません。</em></p>';
			}

			echo '<h3>C. 完了</h3>';
			echo '<p>完了すると、最初は<strong>「見守りモード」</strong>で始まります。迷惑と思われる送信を記録するだけで、<strong>メールは今までどおり届きます</strong>。安心してお使いいただけます。</p>';
			self::form_open( 'finish' );
			echo '<button class="button button-primary button-large" type="submit">セットアップを完了する</button></form>';
		}
		echo '</div>';
	}

	/**
	 * Decision label.
	 *
	 * @param mixed $d Parameter.
	 */
	private static function decision_label( $d ) {
		$map = array(
			'pass'    => '通常の問い合わせ（通過）',
			'block'   => '迷惑と判断し、止めました',
			'monitor' => '迷惑と思われる送信（記録のみ・通しました）',
			'review'  => '営業の疑い（目印を付けて送信しました）',
		);
		return isset( $map[ $d ] ) ? $map[ $d ] : $d;
	}

	/**
	 * Render dashboard.
	 *
	 * @param mixed $s Parameter.
	 */
	private static function render_dashboard( $s ) {
		$tab = self::current_tab();
		self::render_tabs( $tab );
		if ( 'settings' === $tab ) {
			self::render_tab_settings( $s );
		} elseif ( 'cloud' === $tab ) {
			self::render_cloud_section( $s );
		} elseif ( 'help' === $tab ) {
			self::render_tab_help( $s );
		} else {
			self::render_tab_overview( $s );
		}
	}

	/**
	 * Overview tab.
	 *
	 * @param mixed $s Parameter.
	 */
	private static function render_tab_overview( $s ) {
		$st       = AISFG_Report::stats( 7 );
		$enforce  = ( 'enforce' === $s['mode'] );
		$days_run = $s['started_at'] ? (int) floor( ( time() - (int) $s['started_at'] ) / DAY_IN_SECONDS ) : 0;

		self::postbox_open( $enforce ? '迷惑な送信を止めています' : '記録だけしています（まだ止めていません）', $enforce ? 'aisfg-mode-enforce' : 'aisfg-mode-monitor' );
		echo '<p>' . esc_html( $enforce ? '今は防御モードです。' : '今は見守りモードです。' ) . '</p>';
		if ( $enforce ) {
			echo '<p>迷惑と思われる送信は、メールが送られません。</p>';
			self::form_open( 'set_mode' );
			echo '<input type="hidden" name="mode" value="monitor"><button class="button" type="submit">問い合わせが届かないなど、困ったとき：見守りモードに戻す</button></form>';
		} else {
			echo '<p>すべてのメールがこれまでどおり届きます。</p>';
			if ( $days_run >= 7 ) {
				echo '<p>見守りを始めて ' . (int) $days_run . ' 日たちました。下の「最近の検知」を見て、正規の問い合わせが混ざっていなければ、防御モードに切り替えられます。</p>';
			} else {
				echo '<p>まずは1週間ほど、このまま様子を見ることをおすすめします。</p>';
			}
			self::form_open( 'set_mode' );
			echo '<input type="hidden" name="mode" value="enforce"><button class="button button-primary" type="submit">防御モードにする（迷惑な送信を止める）</button></form>';
		}
		self::postbox_close();

		if ( AISFG_Cloud::configured( $s ) ) {
			self::postbox_open( '営業メール判定の状態' );
			if ( AISFG_Report::cloud_errors( 24 ) > 0 ) {
				printf(
					'<div class="notice notice-warning inline"><p><strong>営業メール判定サービスに接続できていません（直近24時間に %d 件）。</strong>この間の営業メールの判定は行っていませんが、問い合わせは通常どおり届いています。<a href="%s">『営業メール判定（有料）』タブ</a>で『契約情報を更新』を押して確認してください。</p></div>',
					(int) AISFG_Report::cloud_errors( 24 ),
					esc_url( self::tab_url( 'cloud' ) )
				);
			}
			list( $lic ) = AISFG_Cloud::license( $s, false );
			if ( is_array( $lic ) && isset( $lic['ticket'] ) && is_array( $lic['ticket'] ) ) {
				$ticket  = $lic['ticket'];
				$remain  = isset( $ticket['remaining'] ) ? (int) $ticket['remaining'] : 0;
				$end     = isset( $ticket['period_end'] ) ? (int) $ticket['period_end'] : 0;
				$end_jst = $end > 0 ? AISFG_Cloud::format_jst( $end ) : '—';
				echo '<p>' . esc_html(
					sprintf(
						'営業メール判定：%s／残り %d 回／有効期限 %s',
						AISFG_Cloud::ticket_reason_label( $ticket ),
						$remain,
						$end_jst
					)
				) . '</p>';
				$notice = AISFG_Cloud::ticket_notice( $ticket );
				if ( '' !== $notice ) {
					echo '<p>' . esc_html( $notice ) . '</p>';
				}
			}
			self::postbox_close();
		}

		self::postbox_open( '件数' );
		echo '<div class="nums">';
		printf( '<div class="num">受け付けた送信<b>%d</b>直近7日間</div>', (int) $st['total'] );
		printf( '<div class="num">通常の問い合わせ<b>%d</b>通過</div>', (int) $st['pass'] );
		$sub = $enforce ? '止めた件数' : '記録のみ（まだ止めていません）';
		if ( $st['review'] > 0 ) {
			$sub .= '／うち営業の疑い ' . (int) $st['review'] . ' 件（目印を付けて送信）';
		}
		printf( '<div class="num">迷惑と思われる送信<b>%d</b>%s</div>', (int) $st['detected'], esc_html( $sub ) );
		echo '</div>';
		$ban = AISFG_Ban::summary();
		if ( $ban['active'] > 0 ) {
			printf(
				'<p style="margin-top:8px">自動でブロック中の接続元(IP)：<strong>%d</strong> 件／入口でブロックした送信：<strong>%s</strong> 件（詳しくは<a href="%s">『設定』タブの『攻撃元の自動ブロック』</a>）</p>',
				(int) $ban['active'],
				esc_html( number_format_i18n( (int) $ban['blocked'] ) ),
				esc_url( self::tab_url( 'settings' ) )
			);
		}
		self::postbox_close();

		self::postbox_open( '最近の検知' );
		echo '<p>「迷惑と思われる」と判断された送信です。<strong>正規のお客様からの問い合わせが混ざっていないか</strong>、ときどきご確認ください。</p>';
		$rows = AISFG_Report::recent_detections( 10 );
		if ( $rows ) {
			echo '<table class="widefat striped"><thead><tr><th>日時</th><th>扱い</th><th>理由</th><th>件数</th></tr></thead><tbody>';
			foreach ( $rows as $r ) {
				printf(
					'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
					esc_html( get_date_from_gmt( $r->last_at ? $r->last_at : $r->created_at, 'n/j H:i' ) ),
					esc_html(
						array(
							'block'   => '止めました',
							'review'  => '目印を付けて送信',
							'monitor' => '記録のみ',
						)[ $r->decision ]
					),
					esc_html( AISFG_Report::reasons_text( $r->reasons ) ),
					esc_html( number_format_i18n( (int) $r->hits ) )
				);
			}
			echo '</tbody></table>';
			echo '<p class="description">同じ理由・同じ接続元(IP)からの送信が 1 時間以内に続くときは、1 行にまとめて「件数」で表します。</p>';
		} else {
			echo '<p><em>まだ検知はありません。</em></p>';
		}
		self::postbox_close();

		$daily = AISFG_Report::daily( 7 );
		$max   = 1;
		foreach ( $daily as $d ) {
			$max = max( $max, $d['pass'] + $d['detected'] );
		}
		self::postbox_open( '日ごとの状況' );
		echo '<table class="widefat striped"><thead><tr><th>日付</th><th>グラフ（緑：通常 ／ 赤：迷惑と思われる送信）</th><th>通常</th><th>迷惑</th></tr></thead><tbody>';
		foreach ( $daily as $date => $d ) {
			printf(
				'<tr><td>%s</td><td><span class="bar" style="width:%dpx;background:#00a32a"></span><span class="bar" style="width:%dpx;background:#d63638"></span></td><td>%d</td><td>%d</td></tr>',
				esc_html( substr( $date, 5 ) ),
				(int) round( $d['pass'] / $max * 260 ),
				(int) round( $d['detected'] / $max * 260 ),
				(int) $d['pass'],
				(int) $d['detected']
			);
		}
		echo '</tbody></table>';
		self::postbox_close();
	}

	/**
	 * Settings tab.
	 *
	 * @param mixed $s Parameter.
	 */
	private static function render_tab_settings( $s ) {
		self::render_ban_section( $s );
		self::render_weekly_report_box( $s );
		self::render_advanced_box( $s );
	}

	/**
	 * Weekly report box.
	 *
	 * @param mixed $s Parameter.
	 */
	private static function render_weekly_report_box( $s ) {
		$opt         = AISFG_Settings::OPTION;
		$admin_email = (string) get_option( 'admin_email' );
		self::postbox_open( '週次レポートメール' );
		echo '<form method="post" action="options.php">';
		settings_fields( 'aisfg_group' );
		printf(
			'<p><input type="hidden" name="%1$s[report_enabled]" value="0"><label><input type="checkbox" name="%1$s[report_enabled]" value="1" %2$s> 週次レポートを受け取る</label></p>',
			esc_attr( $opt ),
			checked( ! empty( $s['report_enabled'] ), true, false )
		);
		printf(
			'<p><label for="aisfg_report_email">送り先</label><br><input type="email" id="aisfg_report_email" name="%1$s[report_email]" value="%2$s" class="regular-text"><br><span class="description">空欄のときは、サイトの管理者メールアドレス（%3$s）に送ります。</span></p>',
			esc_attr( $opt ),
			esc_attr( $s['report_email'] ),
			esc_html( $admin_email )
		);
		submit_button( '保存する', 'secondary' );
		echo '</form>';
		self::form_open( 'test_report' );
		echo '<button class="button" type="submit">今すぐテストメールを送る</button></form>';
		self::postbox_close();
	}

	/**
	 * Advanced settings box.
	 *
	 * @param mixed $s Parameter.
	 */
	private static function render_advanced_box( $s ) {
		self::postbox_open( '詳しい設定' );
		printf( '<p>現在の保護レベル：<strong>%s</strong></p>', esc_html( self::support_level_label( $s['level'] ) ) );
		echo '<p>迷惑な送信をどのくらい厳しく見分けるかを選びます。迷ったら「標準」のままで大丈夫です。数値の詳細も、この下で変えられます。</p>';
		echo '<form method="post" action="options.php">';
		settings_fields( 'aisfg_group' );
		foreach ( AISFG_Settings::presets() as $key => $p ) {
			$vals = $p['values'];
			printf(
				'<label class="lv"><input type="radio" name="%1$s[level]" value="%2$s" %3$s data-min_seconds="%4$d" data-rate_limit="%5$d" data-rate_window_min="%6$d" data-max_urls="%7$d" data-dup_ttl_min="%8$d"> <strong>%9$s</strong><small>%10$s</small></label>',
				esc_attr( AISFG_Settings::OPTION ),
				esc_attr( $key ),
				checked( $s['level'], $key, false ),
				(int) $vals['min_seconds'],
				(int) $vals['rate_limit'],
				(int) $vals['rate_window_min'],
				(int) $vals['max_urls'],
				(int) $vals['dup_ttl_min'],
				esc_html( $p['label'] ),
				esc_html( $p['desc'] )
			);
		}
		echo '<table class="form-table" role="presentation">';
		self::field( $s, 'min_seconds', '最短の送信時間（秒）', 'ページを開いてからこの秒数より早い送信は、機械的な送信とみなします。' );
		self::field( $s, 'rate_limit', '許可する送信回数', '同じ接続元(IP)から、下の時間内に送れる回数です。会社や学校など、同じ接続元(IP)を複数人で使う場合は増やしてください。' );
		self::field( $s, 'rate_window_min', '上の回数を数える時間（分）', '' );
		self::field( $s, 'max_urls', '許可するリンク（URL）の数', '本文にこの数より多いリンクがあると、迷惑と思われる送信とみなします。' );
		self::field( $s, 'dup_ttl_min', '同じ内容を重複とみなす時間（分）', '' );
		self::field( $s, 'token_ttl_hours', '確認情報の有効時間（時間）', 'ページのキャッシュを使っている場合は、長めにしてください。' );
		self::field( $s, 'retention_days', '記録を残す日数', 'これを過ぎた記録は自動で削除されます。' );
		echo '</table>';
		submit_button( '保存する', 'secondary' );
		echo '</form>';
		self::postbox_close();
	}

	/**
	 * Help tab.
	 *
	 * @param mixed $s Parameter.
	 */
	private static function render_tab_help( $s ) {
		$st = AISFG_Report::stats( 7 );
		self::postbox_open( '困ったときの手順' );
		echo '<p><strong>問い合わせが届かない場合：</strong>まず<a href="' . esc_url( self::tab_url( 'overview' ) ) . '">『概要』タブの『見守りモードに戻す』</a>を押してください。すべての送信が届くようになります。</p>';
		self::postbox_close();

		self::postbox_open( 'お問い合わせに貼る内容' );
		echo '<p><strong>サポートに相談する場合：</strong>下の内容をコピーして、お問い合わせに貼り付けてください（個人情報や問い合わせ内容は含まれません）。</p>';
		echo '<textarea readonly rows="20" class="large-text code" data-aisfg-select="1">' . esc_textarea( self::support_info( $s, $st ) ) . '</textarea>';
		self::postbox_close();

		self::postbox_open( 'セットアップのやり直し' );
		self::form_open( 'reset_wizard' );
		echo '<p><button class="button" type="submit">セットアップをやり直す</button></p></form>';
		self::postbox_close();
	}

	/**
	 * Render ban section.
	 *
	 * @param mixed $s Parameter.
	 */
	private static function render_ban_section( $s ) {
		$opt = AISFG_Settings::OPTION;
		$c   = AISFG_Ban::client();
		self::postbox_open( '攻撃元の自動ブロック' );
		echo '<p>隠し欄への入力など、<strong>確かなボットの手がかり</strong>が短い間に続いた接続元(IP)を、一定時間、フォーム送信の入口でブロックします。メール、判定、記録の処理に入る前に終わるので、サーバーの負担が下がります。</p>';
		echo '<p class="description">防御モードのときだけ動きます。見守りモードでは、ブロックしません。</p>';
		echo '<p class="description">一覧に載るのは、防御モードで、隠し欄への入力（HONEYPOT）または確認情報なし（TOKEN_MISSING）が、窓内のしきい値回（既定は 10 分以内に 3 回）続いた接続元(IP)だけです。URL 超過だけでは載りません。プロキシや CDN（Cloudflare など）の裏で「信頼するプロキシ」が空欄のときは、全員を誤認しないよう安全に停止します。</p>';

		if ( 'enforce' === $s['mode'] && ! empty( $s['ban_enabled'] ) && ! $c['safe'] && $c['proxied'] ) {
			echo '<div class="notice notice-warning inline"><p><strong>自動ブロックが動いていません。</strong>このサイトは、プロキシや CDN（Cloudflare など）の裏にある可能性があります。このままブロックすると、すべての訪問者を同じ接続元(IP)と誤認して、全員をブロックしてしまうおそれがあるため、安全のために止めています。下の「信頼するプロキシ」に、プロキシの接続元(IP)の範囲を入力すると動きます。</p></div>';
		}

		echo '<form method="post" action="options.php">';
		settings_fields( 'aisfg_group' );
		echo '<table class="form-table" role="presentation">';
		printf(
			'<tr><th scope="row">自動ブロック</th><td><input type="hidden" name="%1$s[ban_enabled]" value="0"><label><input type="checkbox" name="%1$s[ban_enabled]" value="1" %2$s> 使う</label></td></tr>',
			esc_attr( $opt ),
			checked( ! empty( $s['ban_enabled'] ), true, false )
		);
		printf(
			'<tr><th scope="row">ブロックの条件</th><td><input type="number" name="%1$s[ban_window_min]" value="%2$d" min="1" max="120" class="small-text"> 分以内に、ボットの手がかりが <input type="number" name="%1$s[ban_threshold]" value="%3$d" min="1" max="20" class="small-text"> 回続いたら、<input type="number" name="%1$s[ban_hours]" value="%4$d" min="1" max="720" class="small-text"> 時間ブロックする</td></tr>',
			esc_attr( $opt ),
			(int) $s['ban_window_min'],
			(int) $s['ban_threshold'],
			(int) $s['ban_hours']
		);
		printf(
			'<tr><th scope="row"><label for="aisfg_ban_allow">ブロックしない接続元(IP)</label></th><td><textarea id="aisfg_ban_allow" name="%1$s[ban_allow]" rows="3" class="large-text code" placeholder="203.0.113.10&#10;198.51.100.0/24">%2$s</textarea><br><span class="description">自社や取引先など、ブロックしたくない接続元(IP)（1 行に 1 つ。範囲は 198.51.100.0/24 の形式）。</span></td></tr>',
			esc_attr( $opt ),
			esc_textarea( $s['ban_allow'] )
		);
		printf(
			'<tr><th scope="row"><label for="aisfg_trusted">信頼するプロキシ</label></th><td><textarea id="aisfg_trusted" name="%1$s[trusted_proxies]" rows="3" class="large-text code" placeholder="（通常は空欄）">%2$s</textarea><br><span class="description">Cloudflare や AWS CloudFront、サイト前のリバースプロキシなど、プロキシ・CDN の裏にあるサイトだけ入力します（1 行に 1 つ。例: 173.245.48.0/20）。ここに入れた相手が付けた転送ヘッダーだけを信用して、訪問者の接続元(IP)を求めます。わからないときは空欄のままにしてください。</span></td></tr>',
			esc_attr( $opt ),
			esc_textarea( $s['trusted_proxies'] )
		);
		echo '</table>';
		submit_button( '保存する', 'secondary' );
		echo '</form>';
		self::postbox_close();

		$active = AISFG_Ban::active( 200 );
		self::postbox_open( 'ブロック中の接続元(IP)（' . (int) count( $active ) . ' 件）' );
		if ( $active ) {
			echo '<table class="widefat striped"><thead><tr><th>接続元(IP)</th><th>解除の予定</th><th>入口でブロックした回数</th><th></th></tr></thead><tbody>';
			$ips = array();
			foreach ( array_slice( $active, 0, 50 ) as $b ) {
				$ips[] = $b->ip;
				echo '<tr><td><code>' . esc_html( $b->ip ) . '</code></td><td>' . esc_html( get_date_from_gmt( $b->expires_at, 'n/j H:i' ) ) . '</td><td>' . esc_html( number_format_i18n( (int) $b->blocked ) ) . '</td><td>';
				self::form_open( 'unban' );
				echo '<input type="hidden" name="ip" value="' . esc_attr( $b->ip ) . '"><button class="button button-small" type="submit">解除</button></form></td></tr>';
			}
			echo '</tbody></table>';
			if ( count( $active ) > 50 ) {
				echo '<p class="description">多いため、上位 50 件を表示しています。</p>';
			}
			self::form_open( 'unban_all' );
			echo '<p><button class="button" type="submit">すべて解除する</button></p></form>';
			echo '<p><strong>コピー用（1 行に 1 つ）：</strong>サーバーのファイアウォールや Cloudflare に登録すると、WordPress に届く前に止められます。</p>';
			echo '<textarea readonly rows="6" class="large-text code" data-aisfg-select="1">' . esc_textarea( implode( "\n", $ips ) ) . '</textarea>';
		} else {
			echo '<p><em>ブロック中の接続元(IP)はありません。</em></p>';
		}
		self::postbox_close();

		self::postbox_open( '止めた・検知した送信が多い接続元(IP)の範囲（直近 7 日間）' );
		$top = AISFG_Report::top_ranges( 7, 10 );
		if ( $top ) {
			echo '<table class="widefat striped"><thead><tr><th>範囲</th><th>件数</th></tr></thead><tbody>';
			$ranges = array();
			foreach ( $top as $r ) {
				$ranges[] = AISFG_Report::range_label( $r->ip_masked );
				echo '<tr><td><code>' . esc_html( AISFG_Report::range_label( $r->ip_masked ) ) . '</code></td><td>' . esc_html( number_format_i18n( (int) $r->c ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
			echo '<p class="description">プライバシーのため、記録には IP の末尾を伏せた値を使っています（IPv4 は /24 の範囲）。特定の範囲に集中しているときは、サーバーや Cloudflare で、範囲ごと止める判断材料になります。ただし、同じ範囲を使う本物のお客様も止まるため、慎重に判断してください。</p>';
			echo '<textarea readonly rows="4" class="large-text code" data-aisfg-select="1">' . esc_textarea( implode( "\n", $ranges ) ) . '</textarea>';
		} else {
			echo '<p><em>まだ記録がありません。</em></p>';
		}
		self::postbox_close();
	}

	/**
	 * Print a button-style purchase page link when a URL is configured.
	 *
	 * @param array $s Plugin settings.
	 */
	private static function render_purchase_page_button( array $s ) {
		$url = AISFG_Cloud::purchase_page_link( $s );
		if ( '' === $url ) {
			return;
		}
		$label = ( '' !== $s['cloud_key'] ) ? '購入・更新ページを開く' : '購入ページを開く';
		echo '<p><a class="button" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $label ) . '</a></p>';
		echo '<p class="description">' . esc_html( '購入ページはブラウザで開きます。このサイトのサーバーからは通信しません。ページには、API キーから計算した照会用の値とこのサイトのドメインを渡します（キーそのものは渡しません）。' ) . '</p>';
	}

	/**
	 * Paid-feature bullets shown in the upsell card and when cloud is active.
	 */
	private static function render_cloud_feature_list() {
		echo '<ul><li>有効期間中の辞書ルールによる営業メール判定</li><li>回数制の AI 判定</li><li>有料機能は日本語の問い合わせのみ対応</li></ul>';
	}

	/**
	 * Render cloud section.
	 *
	 * @param mixed $s Parameter.
	 */
	private static function render_cloud_section( $s ) {
		$opt              = AISFG_Settings::OPTION;
		$has_credentials  = '' !== $s['cloud_key'];
		$upsell_dismissed = (bool) get_user_meta( get_current_user_id(), 'aisfg_upsell_dismissed', true );
		$api_ready        = AISFG_Cloud::api_ready();
		$lic              = null;
		$configured       = AISFG_Cloud::configured( $s );
		if ( $configured ) {
			list( $lic ) = AISFG_Cloud::license( $s, false );
		}
		$show_ticket_guides = $configured && is_array( $lic );
		$auto_state         = AISFG_Cloud::auto_off_state( $s );
		$auto_off           = '' !== $auto_state;
		if ( $auto_off ) {
			$s['cloud_enabled'] = 0;
			$configured         = false;
		}
		$ticket       = is_array( $lic ) && isset( $lic['ticket'] ) && is_array( $lic['ticket'] ) ? $lic['ticket'] : array();
		$renewal_open = ! empty( $ticket['renewal_open'] );
		$addon_open   = ! empty( $ticket['addon_open'] );
		$next         = isset( $ticket['next'] ) && is_array( $ticket['next'] ) ? $ticket['next'] : array();
		$remain       = isset( $ticket['remaining'] ) ? (int) $ticket['remaining'] : 0;
		$limit        = isset( $ticket['limit'] ) ? (int) $ticket['limit'] : 0;
		$low_quota    = $addon_open && ( 0 === $remain || ( $limit > 0 && ( $remain / $limit ) <= 0.2 ) );
		$ticket_state = isset( $ticket['state'] ) ? (string) $ticket['state'] : '';
		$show_upsell  = ( ! $has_credentials || empty( $s['cloud_enabled'] ) ) && ! $upsell_dismissed && ! $auto_off;
		$cloud_active = $has_credentials && ! empty( $s['cloud_enabled'] ) && ! $auto_off;

		if ( ! $api_ready ) {
			self::postbox_open( '準備中です' );
			echo '<p>クラウド判定は現在準備中です。</p>';
			self::render_cloudtest_result();
			self::postbox_close();
			return;
		}
		if ( $show_upsell ) {
			self::postbox_open( '無料の防御をすり抜ける営業メールにお悩みの方へ' );
			self::render_cloud_feature_list();
			if ( ! $has_credentials ) {
				echo '<p>購入後、API キーの受け取り用のメールが届きます。表示されたキーをこの画面に貼ってください。</p>';
			}
			self::render_purchase_page_button( $s );
			self::form_open( 'dismiss_upsell' );
			echo '<button class="button button-small" type="submit">この案内を閉じる</button></form>';
			self::postbox_close();
		}

		self::postbox_open( '契約と接続の状況' );
		if ( ! $show_upsell ) {
			self::render_purchase_page_button( $s );
		}
		if ( $cloud_active ) {
			self::render_cloud_feature_list();
		}
		$flash = self::cloud_flash_message();
		if ( '' !== AISFG_Cloud::key_error_state( $s ) ) {
			$key_notice     = AISFG_Cloud::key_error_notice( AISFG_Cloud::key_error_state( $s ) );
			$skip_key_error = self::flash_has_notice( $flash, $key_notice )
				|| self::flash_has_notice( $flash, AISFG_Cloud::KEY_ERROR_NOTICE )
				|| self::flash_has_notice( $flash, 'API キーが正しくありません' )
				|| self::flash_has_notice( $flash, '見つかりません' )
				|| self::flash_has_notice( $flash, AISFG_Cloud::DOMAIN_IN_USE_NOTICE );
			if ( ! $skip_key_error ) {
				echo '<div class="chk ng">' . esc_html( $key_notice ) . '</div>';
			}
		} elseif ( AISFG_Cloud::unbound( $s ) ) {
			if ( ! self::flash_has_notice( $flash, AISFG_Cloud::UNBOUND_NOTICE ) && ! self::flash_has_notice( $flash, AISFG_Cloud::CONSENT_REQUIRED_NOTICE ) ) {
				echo '<div class="chk warn">' . esc_html( AISFG_Cloud::UNBOUND_NOTICE ) . '</div>';
			}
		}
		if ( $auto_off ) {
			$detail = AISFG_Cloud::auto_off_reason_text( AISFG_Cloud::auto_off_reason( $s ) );
			echo '<div class="chk ng"><b>';
			if ( '' !== $detail ) {
				echo esc_html( $detail );
			} else {
				echo '有効期限切れ（または無効）のため営業メール判定を自動で OFF にしました。';
			}
			echo '</b>';
			echo '現在は無料版と同じローカル防御で動作しています。';
			echo '<p>' . esc_html( '更新後は『営業メール判定を使う』を ON にして保存してください。' ) . '</p>';
			echo '</div>';
		}
		if ( $show_ticket_guides ) {
			if ( $renewal_open ) {
				echo '<p>' . esc_html( '更新を受け付けています。期限までに更新すると、残りの回数（回数追加分を含む）は新しい期間に繰り越されます。' ) . '</p>';
			}
			if ( 'expired' === $ticket_state ) {
				echo '<p>' . esc_html( '有効期限が過ぎています。購入すると購入日から新しい1年が始まります（残りの回数は繰り越されません）。' ) . '</p>';
			}
			if ( $low_quota ) {
				echo '<p>' . esc_html( '回数が少なくなっています。購入ページから回数を追加できます。' ) . '</p>';
			}
			if ( isset( $next['limit'] ) ) {
				$nstart = 0;
				if ( ! empty( $next['starts_at'] ) ) {
					$nstart = (int) $next['starts_at'];
				} elseif ( ! empty( $next['period_start'] ) ) {
					$nstart = (int) $next['period_start'];
				}
				$next_jst = $nstart > 0 ? AISFG_Cloud::format_jst( $nstart ) : '—';
				echo '<p>' . esc_html( '更新済み：次の期間は ' . $next_jst . ' から始まります。' ) . '</p>';
			}
		}
		if ( ! $configured ) {
			echo '<p class="description">営業メール判定は OFF です。営業メール判定サービスとは通信しません。</p>';
		} elseif ( is_array( $lic ) ) {
			$bound_label = AISFG_Cloud::bound_domain_label( $s, $lic );
			$in_use      = ( '' !== $bound_label ) ? ( 'このキーは ' . $bound_label . ' で使用中です。' ) : '';
			$summary     = AISFG_Cloud::format_license_summary( $lic );
			if ( '' !== $in_use && ! self::flash_has_notice( $flash, $in_use ) ) {
				echo '<p>' . esc_html( $in_use ) . '</p>';
			}
			if ( ! self::flash_has_notice( $flash, $summary ) ) {
				echo '<p>' . esc_html( $summary ) . '</p>';
			}
			echo '<p class="description">表示は最大約1時間キャッシュされます。「契約情報を更新」で再取得します。</p>';
		} else {
			$fallback = AISFG_Cloud::unbound( $s ) ? AISFG_Cloud::UNBOUND_NOTICE : '契約情報を取得できませんでした。';
			if ( ! self::flash_has_notice( $flash, $fallback ) && ! self::flash_has_notice( $flash, AISFG_Cloud::CONSENT_REQUIRED_NOTICE ) ) {
				echo '<p class="description">' . esc_html( $fallback ) . '</p>';
			}
		}
		if ( $configured ) {
			self::form_open( 'cloud_license_refresh' );
			echo '<button class="button" type="submit">契約情報を更新</button></form>';
		}
		self::render_cloudtest_result();
		self::postbox_close();

		self::postbox_open( '営業メール判定の設定' );
		echo '<p>営業メールの可能性が高い送信を見つけて、<strong>止めずに</strong>、件名に目印を付けて送ります。本物の問い合わせが間違って営業と判定されても、メールは届きます。ボット型のスパムは、これまでどおり止めます。</p>';
		echo '<p class="description">営業メール判定がオンのときは、見守りモードでも判定をサーバーへ送り、AI を使って判定したときだけ回数を消費します。防御モードでは判定結果に応じて件名に目印を付けます。サーバー送信時は最大2,000文字です。</p>';
		echo '<form method="post" action="options.php">';
		settings_fields( 'aisfg_group' );
		echo '<table class="form-table" role="presentation">';
		printf(
			'<tr><th scope="row">営業メール判定を使う</th><td><input type="hidden" name="%1$s[cloud_enabled]" value="0"><label><input type="checkbox" name="%1$s[cloud_enabled]" value="1" %2$s> 営業メール判定サービスで営業メールを判定する（問い合わせ本文を、メールアドレスと電話番号を伏せ字にして送ります。本文は営業メール判定サービスに保存されません）</label></td></tr>',
			esc_attr( $opt ),
			checked( ! empty( $s['cloud_enabled'] ), true, false )
		);
		$host          = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$needs_consent = AISFG_Cloud::needs_domain_consent( $s );
		printf(
			'<tr><th scope="row"><label for="aisfg_cloud_key">APIキー</label></th><td><input type="password" id="aisfg_cloud_key" name="%1$s[cloud_key]" value="" class="regular-text" autocomplete="new-password" placeholder="%2$s"><br><span class="description">ご契約時にお知らせしたキーです。 API キーをお持ちでない方は<a href="%3$s" target="_blank" rel="noopener noreferrer">製品ページへ</a></span>',
			esc_attr( $opt ),
			esc_attr( '' !== $s['cloud_key'] ? '（保存済み。変更するときだけ入力）' : '' ),
			esc_url( AISFG_Cloud::product_page_url() )
		);
		if ( '' !== $s['cloud_key'] && ! AISFG_Cloud::is_locally_bound( $s ) ) {
			echo '<br><span class="description">' . esc_html( 'API キーは保存済みです（画面には表示しません）。' ) . '</span>';
		}
		echo '</td></tr>';
		printf(
			'<tr><th scope="row">営業の疑いの扱い</th><td><label><input type="radio" name="%1$s[review_action]" value="tag" %2$s> 件名に目印を付けて、いつもの宛先に送る</label><br><label><input type="radio" name="%1$s[review_action]" value="route" %3$s> 件名に目印を付けて、下の別の宛先に送る</label></td></tr>',
			esc_attr( $opt ),
			checked( $s['review_action'], 'tag', false ),
			checked( $s['review_action'], 'route', false )
		);
		printf(
			'<tr><th scope="row"><label for="aisfg_review_tag">件名につける目印</label></th><td><input type="text" id="aisfg_review_tag" name="%1$s[review_tag]" value="%2$s" class="regular-text" maxlength="30"><br><span class="description">受信するメールソフトで、この言葉を含むメールを専用のフォルダに振り分けると便利です。</span></td></tr>',
			esc_attr( $opt ),
			esc_attr( $s['review_tag'] )
		);
		printf(
			'<tr><th scope="row"><label for="aisfg_review_email">別の宛先</label></th><td><input type="email" id="aisfg_review_email" name="%1$s[review_email]" value="%2$s" class="regular-text" placeholder="sales-check@example.co.jp"><br><span class="description">上で「別の宛先」を選んだときだけ使います。</span></td></tr>',
			esc_attr( $opt ),
			esc_attr( $s['review_email'] )
		);
		printf(
			'<tr><th scope="row"><label for="aisfg_cloud_timeout">待ち時間（秒）</label></th><td><input type="number" id="aisfg_cloud_timeout" name="%1$s[cloud_timeout]" value="%2$d" min="1" max="15" class="small-text"> <span class="description">営業メール判定サービスの返事をこの秒数まで待ちます。間に合わなければ判定せずに通します（問い合わせは止まりません）。</span></td></tr>',
			esc_attr( $opt ),
			(int) $s['cloud_timeout']
		);
		printf(
			'<tr id="aisfg_domain_consent_row"%1$s><th scope="row">ドメイン固定</th><td><label><input type="checkbox" name="aisfg_domain_confirm" value="1"> %2$s</label></td></tr>',
			$needs_consent ? '' : ' hidden',
			esc_html( 'このキーを ' . $host . ' 専用にします。後から他のサイトに付け替えることはできません。' )
		);
		echo '</table>';
		submit_button( '保存する', 'secondary' );
		echo '</form>';
		if ( '' !== $s['cloud_key'] ) {
			$confirm = 'API キーをこの画面から消します。キーはもう一度表示できないので、控えがない場合は元に戻せません。消しても、このキーはこのサイト（ドメイン）専用のままです。続けますか？';
			self::form_open( 'delete_cloud_key' );
			echo '<p><button class="button" type="submit" data-aisfg-confirm="' . esc_attr( $confirm ) . '">API キーを削除</button></p></form>';
		}
		self::postbox_close();
	}

	/**
	 * Latest cloud-settings flash message, if any.
	 *
	 * @return string
	 */
	private static function cloud_flash_message() {
		$res = get_transient( 'aisfg_cloudtest_' . get_current_user_id() );
		return ( is_array( $res ) && isset( $res[1] ) ) ? (string) $res[1] : '';
	}

	/**
	 * Whether the save flash already contains this notice.
	 *
	 * @param string $flash  Flash text.
	 * @param string $notice Notice to compare.
	 * @return bool
	 */
	private static function flash_has_notice( $flash, $notice ) {
		return '' !== $flash && '' !== $notice && false !== strpos( $flash, $notice );
	}

	/**
	 * Print the latest cloud-test / license flash, if any.
	 */
	private static function render_cloudtest_result() {
		$res = get_transient( 'aisfg_cloudtest_' . get_current_user_id() );
		if ( ! is_array( $res ) ) {
			return;
		}
		delete_transient( 'aisfg_cloudtest_' . get_current_user_id() );
		$mark = ! empty( $res[0] ) ? '✔' : '✖';
		$text = isset( $res[1] ) ? (string) $res[1] : '';
		printf(
			'<div class="chk %1$s">%2$s</div>',
			! empty( $res[0] ) ? 'ok' : 'ng',
			esc_html( $mark . ' ' . $text )
		);
	}

	/**
	 * Print an environment-check body. Link the settings tab when shown there.
	 *
	 * @param string $text Check body.
	 */
	private static function print_env_check_body( $text ) {
		$needle = '『設定』タブ';
		$pos    = strpos( $text, $needle );
		if ( 'settings' !== self::current_tab() || false === $pos ) {
			echo esc_html( $text );
			return;
		}
		echo esc_html( substr( $text, 0, $pos ) );
		echo '<a href="' . esc_url( self::tab_url( 'settings' ) ) . '">' . esc_html( $needle ) . '</a>';
		echo esc_html( substr( $text, $pos + strlen( $needle ) ) );
	}

	/**
	 * Field.
	 *
	 * @param mixed $s Parameter.
	 * @param mixed $key Parameter.
	 * @param mixed $label Parameter.
	 * @param mixed $desc Parameter.
	 */
	private static function field( $s, $key, $label, $desc ) {
		printf(
			'<tr><th scope="row"><label for="aisfg_%1$s">%2$s</label></th><td><input type="number" id="aisfg_%1$s" name="%3$s[%1$s]" value="%4$d" class="small-text"> <span class="description">%5$s</span></td></tr>',
			esc_attr( $key ),
			esc_html( $label ),
			esc_attr( AISFG_Settings::OPTION ),
			(int) $s[ $key ],
			esc_html( $desc )
		);
	}

	/**
	 * Support info.
	 *
	 * @param mixed $s  Settings.
	 * @param mixed $st Stats.
	 * @return string
	 */
	private static function support_info( $s, $st ) {
		global $wp_version;
		$unknown = '確認できない';
		$proxy   = ( '' !== $s['trusted_proxies'] ) ? '設定あり' : 'なし';
		$lines   = array(
			'プラグインの版: ' . AISFG_VERSION,
			'WordPress の版: ' . $wp_version,
			'PHP の版: ' . PHP_VERSION,
			'Contact Form 7 の版: ' . ( defined( 'WPCF7_VERSION' ) ? WPCF7_VERSION : '未有効' ),
			'サイトのドメイン: ' . (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'モード: ' . self::support_mode_label( $s['mode'] ),
			'保護レベル: ' . self::support_level_label( $s['level'] ),
			'自動ブロック: ' . self::support_on_off( $s['ban_enabled'] ) . '（' . (int) $s['ban_threshold'] . '回 / ' . (int) $s['ban_window_min'] . '分 → ' . (int) $s['ban_hours'] . '時間 / 信頼するプロキシ: ' . $proxy . '）',
			'週次レポート: ' . self::support_on_off( $s['report_enabled'] ),
			'詳しい設定: 最短' . (int) $s['min_seconds'] . '秒 / ' . (int) $s['rate_limit'] . '回 / ' . (int) $s['rate_window_min'] . '分あたり / リンク' . (int) $s['max_urls'] . '個 / 重複' . (int) $s['dup_ttl_min'] . '分 / 確認情報' . (int) $s['token_ttl_hours'] . '時間',
			'直近7日: 受付' . (int) $st['total'] . '件 / 通過' . (int) $st['pass'] . '件 / 検知' . (int) $st['detected'] . '件',
			'キャッシュ系プラグイン: ' . ( AISFG_Env::cache_plugins() ? implode( ', ', AISFG_Env::cache_plugins() ) : 'なし' ),
			'営業の疑いの扱い: ' . self::support_review_action_label( $s['review_action'] ),
			'営業メール判定の待ち時間: ' . (int) $s['cloud_timeout'] . '秒',
		);
		if ( empty( $s['cloud_enabled'] ) ) {
			$lines[] = '営業メール判定の連携: 連携していません';
		} else {
			$lic     = AISFG_Cloud::cached_license( $s );
			$ticket  = ( is_array( $lic ) && isset( $lic['ticket'] ) && is_array( $lic['ticket'] ) ) ? $lic['ticket'] : null;
			$lines[] = '営業メール判定の連携: ON';
			$lines[] = 'このサイト専用: ' . self::support_domain_lock_label( $s );
			$lines[] = 'サイト ID: ' . ( is_array( $lic ) && ! empty( $lic['site_id'] ) ? (string) $lic['site_id'] : $unknown );
			$lines[] = 'プラン: ' . self::support_plan_label( $ticket );
			if ( is_array( $ticket ) && isset( $ticket['remaining'], $ticket['limit'] ) ) {
				$lines[] = '残りの回数 / 上限: ' . (int) $ticket['remaining'] . '回 / ' . (int) $ticket['limit'] . '回';
			} else {
				$lines[] = '残りの回数 / 上限: ' . $unknown;
			}
			$end     = is_array( $ticket ) && ! empty( $ticket['period_end'] ) ? AISFG_Cloud::format_jst( (int) $ticket['period_end'] ) : '';
			$lines[] = '有効期限: ' . ( '' !== $end ? $end : $unknown );
			$lines[] = '次の契約: ' . self::support_next_contract_label( $ticket );
			$lines[] = '営業メール判定サービスへの接続エラー（直近24時間）: ' . AISFG_Report::cloud_errors( 24 ) . '件';
			$fetched = is_array( $lic ) && ! empty( $lic['fetched_at'] ) ? AISFG_Cloud::format_jst( (int) $lic['fetched_at'] ) : '';
			$lines[] = '最後に契約情報を取った日時: ' . ( '' !== $fetched ? $fetched : $unknown );
			$lines[] = '接続先: ' . self::support_endpoint_label();
		}
		return implode( "\n", $lines );
	}

	/**
	 * ON / OFF label.
	 *
	 * @param mixed $value Setting value.
	 * @return string
	 */
	private static function support_on_off( $value ) {
		return ! empty( $value ) ? 'ON' : 'OFF';
	}

	/**
	 * Mode label used on the settings screen.
	 *
	 * @param mixed $mode Mode key.
	 * @return string
	 */
	private static function support_mode_label( $mode ) {
		return ( 'enforce' === $mode ) ? '防御モード' : '見守りモード';
	}

	/**
	 * Protection level label used on the settings screen.
	 *
	 * @param mixed $level Level key.
	 * @return string
	 */
	private static function support_level_label( $level ) {
		if ( 'custom' === $level ) {
			return 'カスタム';
		}
		$presets = AISFG_Settings::presets();
		return isset( $presets[ $level ]['label'] ) ? $presets[ $level ]['label'] : '確認できない';
	}

	/**
	 * Review-action label used on the settings screen. No destination email.
	 *
	 * @param mixed $action Review action key.
	 * @return string
	 */
	private static function support_review_action_label( $action ) {
		return ( 'route' === $action )
			? '件名に目印を付けて、下の別の宛先に送る'
			: '件名に目印を付けて、いつもの宛先に送る';
	}

	/**
	 * API endpoint label (default or custom host only).
	 *
	 * @return string
	 */
	private static function support_endpoint_label() {
		if ( ! AISFG_Cloud::is_custom_api_url() ) {
			return '標準';
		}
		$host = (string) wp_parse_url( AISFG_Cloud::api_url(), PHP_URL_HOST );
		return ( '' !== $host ) ? ( 'カスタム（' . $host . '）' ) : 'カスタム';
	}

	/**
	 * Domain-lock status for support text. No HTTP.
	 *
	 * @param array $s Settings.
	 * @return string
	 */
	private static function support_domain_lock_label( array $s ) {
		if ( 'domain_mismatch' === AISFG_Cloud::key_error_state( $s ) ) {
			return '他のサイトで使用中';
		}
		if ( AISFG_Cloud::is_locally_bound( $s ) ) {
			return '設定済み';
		}
		if ( AISFG_Cloud::unbound( $s ) ) {
			return 'まだ設定していません';
		}
		$lic = AISFG_Cloud::cached_license( $s );
		if ( is_array( $lic ) && ! empty( $lic['bound_domain'] ) && ! AISFG_Cloud::domain_matches_site( $lic['bound_domain'] ) ) {
			return '他のサイトで使用中';
		}
		return '確認できない';
	}

	/**
	 * Plan name used on the purchase page.
	 *
	 * @param array|null $ticket Ticket payload.
	 * @return string
	 */
	private static function support_plan_label( $ticket ) {
		if ( ! is_array( $ticket ) ) {
			return '確認できない';
		}
		if ( ! empty( $ticket['plan_label'] ) ) {
			return (string) $ticket['plan_label'];
		}
		$map  = array(
			'lite'     => 'ライト',
			'standard' => 'スタンダード',
			'premium'  => 'プレミアム',
			'business' => 'プレミアム',
		);
		$plan = isset( $ticket['plan'] ) ? (string) $ticket['plan'] : '';
		return isset( $map[ $plan ] ) ? $map[ $plan ] : '確認できない';
	}

	/**
	 * Next-contract line from cached ticket only.
	 *
	 * @param array|null $ticket Ticket payload.
	 * @return string
	 */
	private static function support_next_contract_label( $ticket ) {
		if ( ! is_array( $ticket ) ) {
			return '確認できない';
		}
		$next = isset( $ticket['next'] ) && is_array( $ticket['next'] ) ? $ticket['next'] : array();
		if ( ! isset( $next['limit'] ) ) {
			return 'なし';
		}
		$start = 0;
		if ( ! empty( $next['starts_at'] ) ) {
			$start = (int) $next['starts_at'];
		} elseif ( ! empty( $next['period_start'] ) ) {
			$start = (int) $next['period_start'];
		}
		$end       = ! empty( $next['period_end'] ) ? (int) $next['period_end'] : 0;
		$start_jst = $start > 0 ? AISFG_Cloud::format_jst( $start ) : '確認できない';
		$end_jst   = $end > 0 ? AISFG_Cloud::format_jst( $end ) : '確認できない';
		return 'あり（' . $start_jst . ' から ' . $end_jst . '）';
	}
}
