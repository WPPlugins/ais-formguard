<?php
/**
 * Stats and weekly report mail.
 *
 * @package AIS_FormGuard
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** 集計・やさしい言葉への変換・週次レポート */
class AISFG_Report {

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'aisfg_weekly_report', array( __CLASS__, 'send_weekly' ) );
		if ( ! wp_next_scheduled( 'aisfg_weekly_report' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', 'aisfg_weekly_report' );
		}
	}

	/**
	 * Reason label.
	 *
	 * @param mixed $code Parameter.
	 */
	public static function reason_label( $code ) {
		$map = array(
			'OK'             => '問題なし',
			'HONEYPOT'       => 'ボットが入力する隠し欄に入力がありました',
			'TOKEN_MISSING'  => '送信に必要な確認情報が付いていませんでした',
			'TOKEN_INVALID'  => '確認情報が正しくありませんでした',
			'TOO_FAST'       => 'ページを開いてすぐ（数秒以内）に送信されました',
			'TOKEN_EXPIRED'  => 'ページを開いてから長時間たってから送信されました',
			'RATE_LIMIT'     => '短時間に同じ接続元(IP)から何度も送信されました',
			'TOO_MANY_URLS'  => '本文にリンク（URL）が多く含まれていました',
			'DUPLICATE'      => '同じ内容が繰り返し送信されました',
			// 営業メール対策（管理サーバーによる判定）.
			'SALES_PHRASE'   => '営業メールでよく使われる定型表現が含まれていました',
			'SALES_OFFER'    => 'サービスの売り込みを示す言葉が含まれていました',
			'SALES_MEETING'  => '打ち合わせや面談を依頼する表現が含まれていました',
			'SALES_OPTOUT'   => '一斉送信でよく見られる断り書きが含まれていました',
			'SALES_LIKELY'   => '営業の可能性が高いと判断されました',
			'LLM_SALES'      => 'AIが営業の可能性が高いと判断しました',
			'LLM_SPAM'       => 'AIがスパムの可能性が高いと判断しました',
			'LLM_LEGIT'      => 'AIが通常の問い合わせと判断しました',
			'SPAM_KEYWORDS'  => 'スパムでよく使われる言葉が含まれていました',
			'MANY_URLS'      => '本文にリンク（URL）が非常に多く含まれていました',
			'CLOUD_BLOCK'    => '営業メール判定サービスがスパムと判断しました',
			'CLOUD_ERROR'    => '営業メール判定サービスに接続できなかったため、営業の判定は行っていません',
			'LIMIT_EXCEEDED' => 'AI 判定の回数を使い切ったため、AI 判定は行っていません（辞書ルールによる判定は続けています）',
			'NO_CONTENT'     => '本文が空のため、営業の判定は行っていません',
			'AUTO_BAN'       => '同じ接続元(IP)から、ボットの手がかりが続いたため、自動でブロックしました',
		);
		return isset( $map[ $code ] ) ? $map[ $code ] : $code;
	}

	/**
	 * Reasons text.
	 *
	 * @param mixed $csv Parameter.
	 */
	public static function reasons_text( $csv ) {
		$out = array();
		foreach ( explode( ',', (string) $csv ) as $c ) {
			$c = trim( $c );
			if ( '' !== $c ) {
				$out[] = self::reason_label( $c );
			}
		}
		return implode( ' ／ ', $out );
	}

	/**
	 * Stats.
	 *
	 * @param mixed $days Parameter.
	 */
	public static function stats( $days ) {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- aisfg_log custom table; admin/one-off aggregate
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT decision, SUM(hits) AS c FROM %i WHERE created_at >= %s GROUP BY decision',
				AISFG_Logger::table(),
				$since
			)
		);
		$out  = array(
			'pass'    => 0,
			'block'   => 0,
			'monitor' => 0,
			'review'  => 0,
		);
		foreach ( (array) $rows as $r ) {
			if ( isset( $out[ $r->decision ] ) ) {
				$out[ $r->decision ] = (int) $r->c;
			}
		}
		$out['detected'] = $out['block'] + $out['monitor'] + $out['review'];
		$out['total']    = $out['pass'] + $out['detected'];
		return $out;
	}

	/**
	 * Daily.
	 *
	 * @param mixed $days Parameter.
	 */
	public static function daily( $days ) {
		global $wpdb;
		$tz  = wp_timezone();
		$out = array();
		for ( $i = (int) $days - 1; $i >= 0; $i-- ) {
			$d         = ( new DateTime( 'now', $tz ) )->modify( "-{$i} day" )->format( 'Y-m-d' );
			$out[ $d ] = array(
				'pass'     => 0,
				'detected' => 0,
			);
		}
		$offset = (int) $tz->getOffset( new DateTime( 'now', $tz ) ); // サイトの時間帯と UTC の差（秒）.
		$since  = gmdate( 'Y-m-d H:i:s', time() - ( (int) $days + 1 ) * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- aisfg_log custom table; admin/one-off aggregate
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DATE(DATE_ADD(created_at, INTERVAL %d SECOND)) AS d, decision, SUM(hits) AS c FROM %i WHERE created_at >= %s GROUP BY d, decision',
				$offset,
				AISFG_Logger::table(),
				$since
			)
		);
		foreach ( (array) $rows as $r ) {
			$d = (string) $r->d;
			if ( ! isset( $out[ $d ] ) ) {
				continue;
			}
			if ( 'pass' === $r->decision ) {
				$out[ $d ]['pass'] += (int) $r->c;
			} elseif ( in_array( $r->decision, array( 'block', 'monitor', 'review' ), true ) ) {
				$out[ $d ]['detected'] += (int) $r->c;
			}
		}
		return $out;
	}

	/**
	 * Recent detections.
	 *
	 * @param mixed $limit Parameter.
	 */
	public static function recent_detections( $limit = 10 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- aisfg_log custom table; admin/one-off query
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE decision IN ('block','monitor','review') ORDER BY COALESCE(last_at, created_at) DESC, id DESC LIMIT %d",
				AISFG_Logger::table(),
				(int) $limit
			)
		);
	}

	/**
	 * Range label.
	 *
	 * @param mixed $masked Parameter.
	 */
	public static function range_label( $masked ) {
		if ( false !== strpos( (string) $masked, ':' ) ) {
			return $masked . '/48';
		}
		return $masked . '/24';
	}

	/**
	 * Top ranges.
	 *
	 * @param mixed $days Parameter.
	 * @param mixed $limit Parameter.
	 */
	public static function top_ranges( $days = 7, $limit = 10 ) {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - (int) $days * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- aisfg_log custom table; admin/one-off aggregate
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ip_masked, SUM(hits) AS c FROM %i WHERE created_at >= %s AND decision IN ('block','monitor') AND ip_masked <> '' GROUP BY ip_masked ORDER BY c DESC LIMIT %d",
				AISFG_Logger::table(),
				$since,
				(int) $limit
			)
		);
	}

	/**
	 * Cloud errors.
	 *
	 * @param mixed $hours Parameter.
	 */
	public static function cloud_errors( $hours = 24 ) {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - (int) $hours * HOUR_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- aisfg_log custom table; admin/one-off aggregate
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE(SUM(hits), 0) FROM %i WHERE created_at >= %s AND reasons LIKE %s',
				AISFG_Logger::table(),
				$since,
				'%' . $wpdb->esc_like( 'CLOUD_ERROR' ) . '%'
			)
		);
	}

	/**
	 * Recent all.
	 *
	 * @param mixed $limit Parameter.
	 */
	public static function recent_all( $limit = 3 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- aisfg_log custom table; admin/one-off query
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i ORDER BY id DESC LIMIT %d',
				AISFG_Logger::table(),
				(int) $limit
			)
		);
	}

	/**
	 * Send weekly.
	 *
	 * @param mixed $force Parameter.
	 */
	public static function send_weekly( $force = false ) {
		$s = AISFG_Settings::get();
		if ( true !== $force && ( empty( $s['report_enabled'] ) || empty( $s['setup_done'] ) ) ) {
			return false;
		}
		$to = $s['report_email'] ? $s['report_email'] : get_option( 'admin_email' );
		if ( ! is_email( $to ) ) {
			return false;
		}

		$st   = self::stats( 7 );
		$mode = ( 'enforce' === $s['mode'] )
			? '防御モード（迷惑と思われる送信は、メールが送られません）'
			: '見守りモード（迷惑と思われる送信を記録していますが、まだ止めていません）';

		$body  = "先週（直近7日間）の問い合わせフォームの状況です。\n\n";
		$body .= "・受け付けた送信：{$st['total']} 件\n";
		$body .= "・通常の問い合わせとして通過：{$st['pass']} 件\n";
		$body .= "・迷惑と思われる送信：{$st['detected']} 件\n";
		if ( $st['review'] > 0 ) {
			$body .= "　（うち、営業の疑いで目印を付けて送信：{$st['review']} 件）\n";
		}
		$ban = AISFG_Ban::summary();
		if ( $ban['active'] > 0 ) {
			$body .= "・自動でブロック中の接続元(IP)：{$ban['active']} 件（入口でブロックした送信：{$ban['blocked']} 件）\n";
		}
		$body .= "\n";
		$body .= "現在の状態：{$mode}\n\n";
		if ( 'monitor' === $s['mode'] ) {
			$body .= "見守りの結果に問題がなければ、管理画面から「防御モード」に切り替えられます。\n";
		}
		$body .= '詳しい内容：' . admin_url( 'admin.php?page=' . AISFG_SLUG ) . "\n";

		return wp_mail( $to, '[' . wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . '] 問い合わせフォームの週次レポート', $body );
	}
}
