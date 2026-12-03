<?php
/**
 * GDPR support: privacy policy text, personal data export and erasure.
 *
 * @package PhoneixRise\PhoneixGuard
 */

namespace PhoneixRise\PhoneixGuard\Core;

use PhoneixRise\PhoneixGuard\Admin\CloudMessages;
use PhoneixRise\PhoneixGuard\Events\EventRecorder;
use PhoneixRise\PhoneixGuard\Storage\Queue;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks PhoneixGuard into the WordPress privacy tools (Settings → Privacy and
 * Tools → Export/Erase Personal Data), so site owners in the EU/EEA and UK can
 * answer data subject requests.
 *
 * Personal data PhoneixGuard keeps on the site, per user:
 * - local event history entries about the user (account created/deleted, role changes);
 * - undelivered queued events that contain the user's pseudonymous reference;
 * - which SiteWatcher dashboard messages the user dismissed (user meta).
 *
 * Data already delivered to SiteWatcher is held by the SiteWatcher service; the
 * export/erase response gives the pseudonymous reference to quote to SiteWatcher.
 */
final class Privacy {

	const GROUP = 'phoneixguard';

	/**
	 * Register hooks.
	 */
	public static function register(): void {
		add_action( 'admin_init', array( __CLASS__, 'policy_content' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'add_eraser' ) );
	}

	/**
	 * Suggested text for the site's privacy policy (Settings → Privacy → Policy Guide).
	 */
	public static function policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$host = Environment::api_host();
		$text = '<h2>' . esc_html__( 'Website security monitoring (PhoneixGuard)', 'phoneixguard' ) . '</h2>'
			. '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text. PhoneixGuard does not collect data about site visitors. It only processes data about the site and about its administrators. Adapt this text to your situation and add your SiteWatcher data processing agreement details.', 'phoneixguard' ) . '</p>'
			. '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'phoneixguard' ) . ' </strong>'
			/* translators: %s: SiteWatcher API host name. */
			. esc_html( sprintf( __( 'We use the PhoneixGuard plugin and the SiteWatcher service (%s), operated by PhoneixRise Interactive Pvt. Ltd., to monitor the security and availability of this website. This is in our legitimate interest in keeping the website and your data secure (Art. 6(1)(f) GDPR).', 'phoneixguard' ), $host ) ) . '</p>'
			. '<p>' . esc_html__( 'SiteWatcher receives technical information about this website (software versions, security settings, file checksums and changes made by administrators). When an administrator account is created, deleted or changes role, or an administrator changes plugins, themes or settings, SiteWatcher receives a pseudonymous reference to that account (a keyed hash, not a name or email address). The site administrator email address is sent only as a one-way hash. No data about visitors, comments, customers or orders is sent.', 'phoneixguard' ) . '</p>'
			. '<p>' . esc_html__( 'SiteWatcher acts as our data processor. Monitoring history is kept according to our SiteWatcher account retention settings and is deleted when we close the account.', 'phoneixguard' ) . '</p>';
		wp_add_privacy_policy_content( 'PhoneixGuard', wp_kses_post( $text ) );
	}

	/**
	 * Register the exporter.
	 *
	 * @param mixed $exporters Exporters (array<string,mixed> from WordPress).
	 * @return array<string,mixed>
	 */
	public static function add_exporter( $exporters ): array {
		$exporters                = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::GROUP ] = array(
			'exporter_friendly_name' => __( 'PhoneixGuard', 'phoneixguard' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register the eraser.
	 *
	 * @param mixed $erasers Erasers (array<string,mixed> from WordPress).
	 * @return array<string,mixed>
	 */
	public static function add_eraser( $erasers ): array {
		$erasers                = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::GROUP ] = array(
			'eraser_friendly_name' => __( 'PhoneixGuard', 'phoneixguard' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Export personal data for an email address.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page (single page).
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public static function export( $email, $page = 1 ): array {
		unset( $page );
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$uid   = (int) $user->ID;
		$items = array();

		$items[] = array(
			'group_id'    => self::GROUP,
			'group_label' => __( 'PhoneixGuard security monitoring', 'phoneixguard' ),
			'item_id'     => 'phoneixguard-ref-' . $uid,
			'data'        => array(
				array(
					'name'  => __( 'Pseudonymous reference sent to SiteWatcher', 'phoneixguard' ),
					'value' => EventRecorder::pseudonym( $uid ),
				),
			),
		);

		foreach ( self::history_for( $uid ) as $i => $entry ) {
			$items[] = array(
				'group_id'    => self::GROUP,
				'group_label' => __( 'PhoneixGuard security monitoring', 'phoneixguard' ),
				'item_id'     => 'phoneixguard-event-' . $uid . '-' . $i,
				'data'        => array(
					array(
						'name'  => __( 'Event', 'phoneixguard' ),
						'value' => (string) $entry['type'],
					),
					array(
						'name'  => __( 'Time', 'phoneixguard' ),
						'value' => wp_date( 'Y-m-d H:i:s', (int) $entry['time'] ),
					),
				),
			);
		}

		$dismissed = get_user_meta( $uid, CloudMessages::USER_META, true );
		if ( is_array( $dismissed ) && $dismissed ) {
			$items[] = array(
				'group_id'    => self::GROUP,
				'group_label' => __( 'PhoneixGuard security monitoring', 'phoneixguard' ),
				'item_id'     => 'phoneixguard-dismissed-' . $uid,
				'data'        => array(
					array(
						'name'  => __( 'Dismissed dashboard messages', 'phoneixguard' ),
						'value' => implode( ', ', array_keys( $dismissed ) ),
					),
				),
			);
		}

		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * Erase personal data for an email address.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page (single page).
	 * @return array{items_removed:bool,items_retained:bool,messages:array<int,string>,done:bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		unset( $page );
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}
		$uid     = (int) $user->ID;
		$ref     = EventRecorder::pseudonym( $uid );
		$removed = false;

		$history = Options::get_array( Options::EVENT_HISTORY );
		$kept    = array_values(
			array_filter(
				$history,
				static function ( $entry ) use ( $uid ) {
					return ! self::is_about( $entry, $uid );
				}
			)
		);
		if ( count( $kept ) !== count( $history ) ) {
			Options::put( Options::EVENT_HISTORY, $kept );
			$removed = true;
		}
		if ( Queue::remove_containing( $ref ) > 0 ) {
			$removed = true;
		}
		if ( delete_user_meta( $uid, CloudMessages::USER_META ) ) {
			$removed = true;
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => true,
			'messages'       => array(
				/* translators: %s: pseudonymous user reference. */
				sprintf( __( 'PhoneixGuard: events already delivered to SiteWatcher are held by the SiteWatcher service under the pseudonymous reference %s. To erase them, send this reference to SiteWatcher support or delete the history from your SiteWatcher dashboard.', 'phoneixguard' ), $ref ),
			),
			'done'           => true,
		);
	}

	/**
	 * Local history entries about a user.
	 *
	 * @param int $uid User ID.
	 * @return array<int,array<string,mixed>>
	 */
	private static function history_for( int $uid ): array {
		return array_values(
			array_filter(
				Options::get_array( Options::EVENT_HISTORY ),
				static function ( $entry ) use ( $uid ) {
					return self::is_about( $entry, $uid );
				}
			)
		);
	}

	/**
	 * Is a history entry about this user? Subjects are "u{ID}" or "u{ID}|roles".
	 *
	 * @param mixed $entry Entry.
	 * @param int   $uid   User ID.
	 */
	private static function is_about( $entry, int $uid ): bool {
		if ( ! is_array( $entry ) || ! isset( $entry['subject'] ) ) {
			return false;
		}
		$subject = (string) $entry['subject'];
		return 'u' . $uid === $subject || 0 === strpos( $subject, 'u' . $uid . '|' );
	}
}
