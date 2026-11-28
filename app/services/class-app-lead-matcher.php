<?php
/**
 * OptiVio — Deterministic correlation for app_leads (TerenPRO) and mirroring into calls.
 *
 * Matching priority:
 *  1. Direct attribution (gclid/gbraid/wbraid/utm/referrer) -> confidence 100
 *  2. Visitor ID (ovc_vid matching phone_clicks.visitor_id) -> confidence 100
 *  3. Contact HMAC matching WordPress form_entries [-7d, +1h] -> confidence 95
 *  4. Phone click time window [-30m, +10m] (for contact_channel = phone) -> confidence 90/70/50
 *  5. None (direct/other from source) -> confidence 0
 *
 * Phone leads with a decided outcome are mirrored into `calls` (via app_lead_id)
 * so existing call & Google Ads reports work without modification.
 *
 * @package   OptiVio
 * @author    Stefan Iftimie, founder Ahoi Digital SRL <https://www.ahoi.ro/>
 * @copyright 2026 Ahoi Digital SRL
 */

declare( strict_types = 1 );

namespace OptiVio\Services;

use OptiVio\Core\Database;
use OptiVio\Repositories\Sites_Repository;

defined( 'OPTIVIO_ROOT' ) || exit;

/**
 * Deterministic lead matcher and calls mirror.
 */
final class App_Lead_Matcher {

	private const PHONE_BEFORE_SECONDS = 1800;
	private const PHONE_AFTER_SECONDS  = 600;
	private const FORM_BEFORE_SECONDS  = 604800; // 7 days.
	private const FORM_AFTER_SECONDS   = 3600;   // 1 hour.

	/**
	 * Derives the 32-byte binary HMAC key from a php_app site's connector secret.
	 *
	 * Formula (spec §7.2): HMAC-SHA256( key = connector_secret, msg = "terenpro:contact:v1" )
	 *
	 * @param string $connector_secret Plain connector secret.
	 * @return string 32 raw bytes.
	 */
	public static function contact_hmac_key( string $connector_secret ): string {
		return hash_hmac( 'sha256', 'terenpro:contact:v1', $connector_secret, true );
	}

	/**
	 * Computes the contact HMAC hex digest (last 9 phone digits or lowercase trimmed email).
	 *
	 * @param string $connector_secret Plain connector secret.
	 * @param string $normalized_value Normalized phone (9 digits) or email.
	 * @return string 64-char hex digest.
	 */
	public static function contact_hmac( string $connector_secret, string $normalized_value ): string {
		return hash_hmac( 'sha256', $normalized_value, self::contact_hmac_key( $connector_secret ) );
	}

	/**
	 * Correlates a batch of leads from one php_app site and syncs their calls mirror.
	 *
	 * @param int        $site_id     php_app site id.
	 * @param int        $business_id Business id.
	 * @param array<int> $lead_ids    Lead ids.
	 * @return int Matched count.
	 */
	public static function match_batch( int $site_id, int $business_id, array $lead_ids ): int {
		if ( empty( $lead_ids ) ) {
			return 0;
		}
		$secret  = Sites_Repository::connector_secret( $site_id );
		$matched = 0;
		foreach ( $lead_ids as $lead_id ) {
			if ( self::match_lead( (int) $lead_id, $business_id, $secret ) ) {
				++$matched;
			}
		}
		return $matched;
	}

	/**
	 * Matches recent unlinked app_leads of a business (called from cron calls.match).
	 *
	 * @param int $business_id Business id.
	 * @return int Matched count.
	 */
	public static function match_unlinked( int $business_id ): int {
		$rows = Database::instance()->get_results(
			"SELECT id, site_id FROM app_leads
			 WHERE business_id = ? AND deleted = 0 AND match_method = 'none'
				AND received_at > UTC_TIMESTAMP() - INTERVAL 7 DAY
			 ORDER BY received_at ASC LIMIT 200",
			array( $business_id )
		);
		if ( empty( $rows ) ) {
			return 0;
		}
		$secrets = array();
		$matched = 0;
		foreach ( $rows as $row ) {
			$sid = (int) $row['site_id'];
			if ( ! array_key_exists( $sid, $secrets ) ) {
				$secrets[ $sid ] = Sites_Repository::connector_secret( $sid );
			}
			if ( self::match_lead( (int) $row['id'], $business_id, $secrets[ $sid ] ) ) {
				++$matched;
			}
		}
		return $matched;
	}

	/**
	 * Correlates one app_lead and syncs its mirror row in calls.
	 *
	 * @param int         $lead_id     Lead id.
	 * @param int         $business_id Business id.
	 * @param string|null $secret      php_app connector secret (for contact_hash matching).
	 * @return bool True when attributed to a concrete source/click/form.
	 */
	public static function match_lead( int $lead_id, int $business_id, ?string $secret ): bool {
		$db   = Database::instance();
		$lead = $db->get_row( 'SELECT * FROM app_leads WHERE id = ? AND business_id = ?', array( $lead_id, $business_id ) );
		if ( null === $lead ) {
			return false;
		}
		if ( ! empty( $lead['deleted'] ) ) {
			self::delete_call_mirror( $lead_id );
			return false;
		}

		$update = array();

		// 1. Direct attribution present on the lead itself.
		if ( self::has_direct_attribution( $lead ) ) {
			$channel                    = Attribution::channel( $lead, '' );
			$update['channel']          = $channel;
			$update['match_method']     = 'attribution';
			$update['match_confidence'] = 100;
			$update['ads_campaign_id']  = self::find_ads_campaign( $business_id, $lead['utm_campaign'] );
		} elseif ( 'none' === (string) $lead['match_method'] ) {
			// 2. Visitor ID match against phone_clicks.
			$matched = false;
			if ( null !== $lead['visitor_id'] && '' !== (string) $lead['visitor_id'] ) {
				$click = $db->get_row(
					'SELECT pc.* FROM phone_clicks pc
					 JOIN sites s ON s.id = pc.site_id
					 WHERE s.business_id = ? AND pc.visitor_id = ?
					 ORDER BY ABS(TIMESTAMPDIFF(SECOND, pc.occurred_at, ?)) ASC LIMIT 1',
					array( $business_id, $lead['visitor_id'], $lead['received_at'] )
				);
				if ( null !== $click ) {
					$update                     = self::inherit_from_click( $lead, $click, $business_id );
					$update['match_method']     = 'visitor_id';
					$update['match_confidence'] = 100;
					$matched                    = true;
				}
			}

			// 3. Contact HMAC match against WordPress form_entries.
			if ( ! $matched && null !== $secret && ( null !== $lead['phone_hmac'] || null !== $lead['email_hmac'] ) ) {
				$entry = self::match_form_entry_by_hmac( $business_id, $lead, $secret );
				if ( null !== $entry ) {
					$update                     = self::inherit_from_form( $lead, $entry, $business_id );
					$update['match_method']     = 'contact_hash';
					$update['match_confidence'] = 95;
					$matched                    = true;
				}
			}

			// 4. Phone click time window for phone leads.
			if ( ! $matched && 'phone' === (string) $lead['contact_channel'] ) {
				$candidates = $db->get_results(
					'SELECT pc.*, ABS(TIMESTAMPDIFF(SECOND, pc.occurred_at, ?)) AS diff_sec
					 FROM phone_clicks pc
					 JOIN sites s ON s.id = pc.site_id
					 WHERE s.business_id = ?
						AND pc.occurred_at BETWEEN ? - INTERVAL ? SECOND AND ? + INTERVAL ? SECOND
						AND NOT EXISTS (SELECT 1 FROM calls c2 WHERE c2.phone_click_id = pc.id)
						AND NOT EXISTS (SELECT 1 FROM app_leads al2 WHERE al2.phone_click_id = pc.id AND al2.id <> ?)
					 ORDER BY diff_sec ASC LIMIT 5',
					array(
						$lead['received_at'],
						$business_id,
						$lead['received_at'],
						self::PHONE_BEFORE_SECONDS,
						$lead['received_at'],
						self::PHONE_AFTER_SECONDS,
						$lead_id,
					)
				);
				if ( ! empty( $candidates ) ) {
					$best                       = $candidates[0];
					$diff                       = (int) $best['diff_sec'];
					$confidence                 = count( $candidates ) > 1 ? 50 : ( $diff <= 300 ? 90 : 70 );
					$update                     = self::inherit_from_click( $lead, $best, $business_id );
					$update['match_method']     = 'phone_click_window';
					$update['match_confidence'] = $confidence;
					$matched                    = true;
				}
			}

			// 5. Fallback channel when unmatched.
			if ( ! $matched ) {
				$src_lower                  = strtolower( (string) ( $lead['source_code'] ?? '' ) );
				$is_known_offline           = false !== strpos( $src_lower, 'vechi' ) || false !== strpos( $src_lower, 'colaborator' ) || false !== strpos( $src_lower, 'mentenant' );
				$update['channel']          = $is_known_offline ? 'other' : 'direct';
				$update['match_method']     = 'none';
				$update['match_confidence'] = 0;
			}
		}

		if ( ! empty( $update ) ) {
			$db->update( 'app_leads', $update, array( 'id' => $lead_id ) );
			$lead = array_merge( $lead, $update );
		}

		self::sync_call_mirror( $lead );
		return 'none' !== (string) ( $lead['match_method'] ?? 'none' );
	}

	/**
	 * Mirrors a phone app_lead (with outcome) into the calls table.
	 *
	 * @param array $lead app_leads row.
	 * @return void
	 */
	public static function sync_call_mirror( array $lead ): void {
		$lead_id = (int) $lead['id'];
		if ( ! empty( $lead['deleted'] ) || 'phone' !== (string) $lead['contact_channel'] || null === $lead['outcome'] || '' === (string) $lead['outcome'] ) {
			if ( ! empty( $lead['call_id'] ) ) {
				self::delete_call_mirror( $lead_id );
			}
			return;
		}

		$db      = Database::instance();
		$revenue = self::collected_revenue_for_lead( $lead_id );
		$site_id = (int) $lead['site_id'];
		if ( ! empty( $lead['phone_click_id'] ) ) {
			$click_site = $db->get_var( 'SELECT site_id FROM phone_clicks WHERE id = ?', array( (int) $lead['phone_click_id'] ) );
			if ( null !== $click_site ) {
				$site_id = (int) $click_site;
			}
		}

		$existing_id = $db->get_var( 'SELECT id FROM calls WHERE app_lead_id = ?', array( $lead_id ) );
		$call_row    = array(
			'business_id'     => (int) $lead['business_id'],
			'site_id'         => $site_id,
			'phone_click_id'  => ! empty( $lead['phone_click_id'] ) ? (int) $lead['phone_click_id'] : null,
			'call_time'       => $lead['received_at'],
			'outcome'         => $lead['outcome'],
			'outcome_note'    => $lead['outcome_label'] ?? $lead['outcome_code'],
			'revenue_amount'  => $revenue > 0 ? $revenue : null,
			'currency'        => 'RON',
			'ads_campaign_id' => ! empty( $lead['ads_campaign_id'] ) ? (int) $lead['ads_campaign_id'] : null,
			'keyword_text'    => $lead['utm_term'],
			'channel'         => $lead['channel'],
			'source'          => 'tracking',
		);

		if ( null !== $existing_id ) {
			$db->update( 'calls', $call_row, array( 'id' => (int) $existing_id ) );
			$call_id = (int) $existing_id;
		} else {
			$call_row['app_lead_id'] = $lead_id;
			$call_id                 = $db->insert( 'calls', $call_row );
		}

		if ( (int) ( $lead['call_id'] ?? 0 ) !== $call_id ) {
			$db->update( 'app_leads', array( 'call_id' => $call_id ), array( 'id' => $lead_id ) );
		}
	}

	/**
	 * Deletes the mirrored call row for a lead (when deleted or no longer phone/decided).
	 *
	 * @param int $lead_id Lead id.
	 * @return void
	 */
	public static function delete_call_mirror( int $lead_id ): void {
		$db = Database::instance();
		$db->delete( 'calls', array( 'app_lead_id' => $lead_id ) );
		$db->update( 'app_leads', array( 'call_id' => null ), array( 'id' => $lead_id ) );
	}

	/**
	 * Recalculates revenue_amount on mirrored calls for all leads of a php_app site.
	 *
	 * @param int $site_id php_app site id.
	 * @return void
	 */
	public static function refresh_call_revenues( int $site_id ): void {
		Database::instance()->query(
			"UPDATE calls c
			 JOIN app_leads l ON l.id = c.app_lead_id
			 SET c.revenue_amount = (
				SELECT NULLIF(COALESCE(SUM(j.revenue_total), 0), 0)
				FROM app_jobs j
				WHERE j.lead_id = l.id AND j.deleted = 0 AND j.status IN ('collected', 'settled')
			 )
			 WHERE l.site_id = ?",
			array( $site_id )
		);
	}

	/**
	 * Sums collected/settled revenue for a lead.
	 *
	 * @param int $lead_id Lead id.
	 * @return float
	 */
	private static function collected_revenue_for_lead( int $lead_id ): float {
		$sum = Database::instance()->get_var(
			"SELECT COALESCE(SUM(revenue_total), 0) FROM app_jobs WHERE lead_id = ? AND deleted = 0 AND status IN ('collected', 'settled')",
			array( $lead_id )
		);
		return round( (float) $sum, 2 );
	}

	/**
	 * Whether a lead already carries direct click/UTM/referrer attribution.
	 *
	 * @param array $lead Lead row.
	 * @return bool
	 */
	private static function has_direct_attribution( array $lead ): bool {
		foreach ( array( 'gclid', 'gbraid', 'wbraid', 'utm_source', 'utm_medium', 'utm_campaign', 'referrer' ) as $col ) {
			if ( ! empty( $lead[ $col ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Finds a WordPress form_entry of the same business matching phone_hmac or email_hmac.
	 *
	 * @param int    $business_id Business id.
	 * @param array  $lead        Lead row.
	 * @param string $secret      php_app connector secret.
	 * @return array|null
	 */
	private static function match_form_entry_by_hmac( int $business_id, array $lead, string $secret ): ?array {
		$entries = Database::instance()->get_results(
			'SELECT fe.* FROM form_entries fe
			 JOIN sites s ON s.id = fe.site_id
			 WHERE s.business_id = ?
				AND fe.occurred_at BETWEEN ? - INTERVAL ? SECOND AND ? + INTERVAL ? SECOND
				AND fe.spam_override <> \'marked_spam\'
				AND (fe.spam_status <> \'spam\' OR fe.spam_override = \'marked_clean\')
			 ORDER BY ABS(TIMESTAMPDIFF(SECOND, fe.occurred_at, ?)) ASC LIMIT 100',
			array(
				$business_id,
				$lead['received_at'],
				self::FORM_BEFORE_SECONDS,
				$lead['received_at'],
				self::FORM_AFTER_SECONDS,
				$lead['received_at'],
			)
		);
		if ( empty( $entries ) ) {
			return null;
		}

		$key = self::contact_hmac_key( $secret );
		foreach ( $entries as $entry ) {
			$fields = Event_Ingestor::decrypt_fields( $entry );
			if ( empty( $fields ) ) {
				continue;
			}
			if ( ! empty( $lead['phone_hmac'] ) ) {
				$phone  = Spam_Scorer::find_phone( $fields );
				$digits = null !== $phone ? (string) preg_replace( '/\D/', '', $phone ) : '';
				if ( strlen( $digits ) >= 9 ) {
					$computed = hash_hmac( 'sha256', substr( $digits, -9 ), $key );
					if ( hash_equals( (string) $lead['phone_hmac'], $computed ) ) {
						return $entry;
					}
				}
			}
			if ( ! empty( $lead['email_hmac'] ) ) {
				$email = Spam_Scorer::find_email( $fields );
				if ( null !== $email && '' !== $email ) {
					$computed = hash_hmac( 'sha256', strtolower( trim( $email ) ), $key );
					if ( hash_equals( (string) $lead['email_hmac'], $computed ) ) {
						return $entry;
					}
				}
			}
		}
		return null;
	}

	/**
	 * Builds lead attribution update from a matched phone_click.
	 *
	 * @param array $lead        Lead row.
	 * @param array $click       phone_clicks row.
	 * @param int   $business_id Business id.
	 * @return array<string,mixed>
	 */
	private static function inherit_from_click( array $lead, array $click, int $business_id ): array {
		$campaign = $lead['utm_campaign'] ?? $click['utm_campaign'];
		return array(
			'phone_click_id'  => (int) $click['id'],
			'channel'         => (string) $click['channel'],
			'gclid'           => $lead['gclid'] ?? $click['gclid'],
			'gbraid'          => $lead['gbraid'] ?? ( $click['gbraid'] ?? null ),
			'wbraid'          => $lead['wbraid'] ?? ( $click['wbraid'] ?? null ),
			'utm_source'      => $lead['utm_source'] ?? $click['utm_source'],
			'utm_medium'      => $lead['utm_medium'] ?? $click['utm_medium'],
			'utm_campaign'    => $campaign,
			'utm_term'        => $lead['utm_term'] ?? $click['utm_term'],
			'utm_content'     => $lead['utm_content'] ?? $click['utm_content'],
			'referrer'        => $lead['referrer'] ?? $click['referrer'],
			'landing_page'    => $lead['landing_page'] ?? $click['landing_page'],
			'ads_campaign_id' => self::find_ads_campaign( $business_id, $campaign ),
		);
	}

	/**
	 * Builds lead attribution update from a matched form_entry.
	 *
	 * @param array $lead        Lead row.
	 * @param array $entry       form_entries row.
	 * @param int   $business_id Business id.
	 * @return array<string,mixed>
	 */
	private static function inherit_from_form( array $lead, array $entry, int $business_id ): array {
		$campaign = $lead['utm_campaign'] ?? $entry['utm_campaign'];
		return array(
			'form_entry_id'   => (int) $entry['id'],
			'channel'         => (string) $entry['channel'],
			'gclid'           => $lead['gclid'] ?? $entry['gclid'],
			'gbraid'          => $lead['gbraid'] ?? ( $entry['gbraid'] ?? null ),
			'wbraid'          => $lead['wbraid'] ?? ( $entry['wbraid'] ?? null ),
			'utm_source'      => $lead['utm_source'] ?? $entry['utm_source'],
			'utm_medium'      => $lead['utm_medium'] ?? $entry['utm_medium'],
			'utm_campaign'    => $campaign,
			'utm_term'        => $lead['utm_term'] ?? $entry['utm_term'],
			'utm_content'     => $lead['utm_content'] ?? ( $entry['utm_content'] ?? null ),
			'referrer'        => $lead['referrer'] ?? $entry['referrer'],
			'landing_page'    => $lead['landing_page'] ?? $entry['landing_page'],
			'ads_campaign_id' => self::find_ads_campaign( $business_id, $campaign ),
		);
	}

	/**
	 * Matches utm_campaign name against ads_campaigns of the same business.
	 *
	 * @param int         $business_id  Business id.
	 * @param string|null $utm_campaign Campaign name.
	 * @return int|null
	 */
	private static function find_ads_campaign( int $business_id, ?string $utm_campaign ): ?int {
		if ( null === $utm_campaign || '' === trim( $utm_campaign ) ) {
			return null;
		}
		$id = Database::instance()->get_var(
			'SELECT ac.id FROM ads_campaigns ac
			 JOIN sites s ON s.id = ac.site_id
			 WHERE s.business_id = ? AND ac.name = ?
			 ORDER BY ac.id DESC LIMIT 1',
			array( $business_id, trim( $utm_campaign ) )
		);
		return null !== $id ? (int) $id : null;
	}
}
