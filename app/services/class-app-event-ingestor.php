<?php
/**
 * OptiVio — Ingests snapshot upsert events from PHP apps (TerenPRO):
 * lead_upsert, job_upsert, contract_upsert.
 *
 * Strictly deterministic (zero AI, RULES R5). Validates schema, UUID, entity key,
 * monotonically increasing version, timestamps and enums. Never stores raw JSON bodies.
 *
 * @package   OptiVio
 * @author    Stefan Iftimie, founder Ahoi Digital SRL <https://www.ahoi.ro/>
 * @copyright 2026 Ahoi Digital SRL
 */

declare( strict_types = 1 );

namespace OptiVio\Services;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use OptiVio\Core\Database;

defined( 'OPTIVIO_ROOT' ) || exit;

/**
 * Snapshot event ingestor for connected PHP applications.
 */
final class App_Event_Ingestor {

	/**
	 * Supported payload schema version.
	 */
	public const SCHEMA_VERSION = 1;

	/**
	 * Maximum age in days accepted by /api/connector/v1/backfill.
	 */
	public const BACKFILL_MAX_DAYS = 730;

	/**
	 * Allowed contact channels.
	 */
	public const CONTACT_CHANNELS = array( 'phone', 'form', 'email', 'whatsapp', 'app' );

	/**
	 * Allowed lead statuses.
	 */
	public const LEAD_STATUSES = array( 'new', 'callback', 'scheduled', 'refused', 'closed' );

	/**
	 * Allowed lead outcomes.
	 */
	public const LEAD_OUTCOMES = array( 'accepted', 'rejected_capacity', 'rejected_area', 'rejected_job_type', 'rejected_price', 'missed', 'spam', 'other' );

	/**
	 * Allowed job statuses.
	 */
	public const JOB_STATUSES = array( 'new', 'scheduled', 'en_route', 'on_site', 'completed', 'invoiced', 'collected', 'settled', 'cancelled' );

	/**
	 * Allowed contract statuses.
	 */
	public const CONTRACT_STATUSES = array( 'active', 'suspended', 'ended' );

	/**
	 * Ingests a single snapshot event for a php_app site.
	 *
	 * @param array  $site     Site row (id, business_id, cms).
	 * @param string $type     lead_upsert|job_upsert|contract_upsert.
	 * @param array  $e        Event payload.
	 * @param bool   $backfill Whether backfill time window applies.
	 * @return array<string,mixed>
	 */
	public static function ingest_event( array $site, string $type, array $e, bool $backfill ): array {
		$schema = isset( $e['schema'] ) && is_int( $e['schema'] ) ? $e['schema'] : ( isset( $e['schema'] ) && is_numeric( $e['schema'] ) ? (int) $e['schema'] : 0 );
		if ( self::SCHEMA_VERSION !== $schema ) {
			return array( 'status' => 'invalid', 'error' => 'schema' );
		}

		$uuid = strtolower( trim( (string) ( $e['uuid'] ?? '' ) ) );
		if ( ! self::is_uuid( $uuid ) ) {
			return array( 'status' => 'invalid', 'error' => 'uuid' );
		}

		$expected_kind = match ( $type ) {
			'lead_upsert'     => 'request',
			'job_upsert'      => 'job',
			'contract_upsert' => 'contract',
			default           => '',
		};
		$key = trim( (string) ( $e['key'] ?? '' ) );
		if ( strlen( $key ) > 120 || ! preg_match( '/^terenpro:[a-z0-9-]+:' . $expected_kind . ':([0-9]+)$/', $key, $m ) ) {
			return array( 'status' => 'invalid', 'error' => 'key' );
		}
		$external_id_from_key = (int) $m[1];

		$version = self::positive_int( $e['version'] ?? null );
		if ( null === $version ) {
			return array( 'status' => 'invalid', 'error' => 'version' );
		}

		$occurred_at = self::parse_event_time( $e['occurred_at'] ?? null, $backfill );
		if ( null === $occurred_at ) {
			return array( 'status' => 'invalid', 'error' => 'occurred_at' );
		}

		$deleted = ! empty( $e['deleted'] );
		$site_id = (int) $site['id'];
		$biz_id  = (int) $site['business_id'];

		// Validate entity payload BEFORE recording receipt so invalid payloads never block a fixed retry.
		$row = null;
		if ( ! $deleted ) {
			$validated = match ( $type ) {
				'lead_upsert'     => self::validate_lead( $e['lead'] ?? null, $external_id_from_key ),
				'job_upsert'      => self::validate_job( $e['job'] ?? null, $external_id_from_key ),
				'contract_upsert' => self::validate_contract( $e['contract'] ?? null, $external_id_from_key ),
				default           => array( 'error' => 'unknown_type' ),
			};
			if ( isset( $validated['error'] ) ) {
				return array( 'status' => 'invalid', 'error' => $validated['error'] );
			}
			$row = $validated['row'];
		}

		// Idempotency on delivery UUID.
		$db      = Database::instance();
		$receipt = $db->query(
			'INSERT IGNORE INTO app_event_receipts (site_id, event_uuid, received_at) VALUES (?, ?, UTC_TIMESTAMP())',
			array( $site_id, $uuid )
		);
		if ( 0 === $receipt->rowCount() ) {
			return array( 'status' => 'duplicate' );
		}

		$table = match ( $type ) {
			'lead_upsert'     => 'app_leads',
			'job_upsert'      => 'app_jobs',
			'contract_upsert' => 'app_contracts',
		};

		$existing = $db->get_row(
			'SELECT id, version FROM ' . $table . ' WHERE site_id = ? AND entity_key = ?',
			array( $site_id, $key )
		);
		if ( null !== $existing && $version <= (int) $existing['version'] ) {
			return array( 'status' => 'stale' );
		}

		$meta = array(
			'version'         => $version,
			'last_event_uuid' => $uuid,
			'deleted'         => $deleted ? 1 : 0,
			'updated_at'      => Database::now(),
		);

		if ( $deleted ) {
			if ( null !== $existing ) {
				$db->update( $table, $meta, array( 'id' => (int) $existing['id'] ) );
				$entity_id = (int) $existing['id'];
				if ( 'lead_upsert' === $type ) {
					App_Lead_Matcher::delete_call_mirror( $entity_id );
				}
				return array(
					'status'   => 'updated',
					'_lead_id' => 'lead_upsert' === $type ? $entity_id : 0,
				);
			}

			// Tombstone for an entity not yet seen: insert minimal deleted record.
			$tombstone = array_merge(
				$meta,
				array(
					'site_id'     => $site_id,
					'business_id' => $biz_id,
					'entity_key'  => $key,
					'external_id' => $external_id_from_key,
				),
				self::tombstone_defaults( $type, $occurred_at )
			);
			$entity_id = $db->insert( $table, $tombstone );
			return array(
				'status'   => 'stored',
				'_lead_id' => 'lead_upsert' === $type ? $entity_id : 0,
			);
		}

		$payload = array_merge( $row, $meta );
		if ( null !== $existing ) {
			$db->update( $table, $payload, array( 'id' => (int) $existing['id'] ) );
			return array(
				'status'   => 'updated',
				'_lead_id' => 'lead_upsert' === $type ? (int) $existing['id'] : 0,
			);
		}

		$payload['site_id']     = $site_id;
		$payload['business_id'] = $biz_id;
		$payload['entity_key']  = $key;
		$entity_id              = $db->insert( $table, $payload );
		return array(
			'status'   => 'stored',
			'_lead_id' => 'lead_upsert' === $type ? $entity_id : 0,
		);
	}

	/**
	 * Post-batch linking, deterministic correlation and calls mirror sync.
	 *
	 * @param array      $site          Site row.
	 * @param array<int> $touched_leads Lead ids created/updated in this batch.
	 * @param bool       $touched_jobs  Whether any job_upsert succeeded.
	 * @param bool       $touched_ctrs  Whether any contract_upsert succeeded.
	 * @return void
	 */
	public static function after_batch( array $site, array $touched_leads, bool $touched_jobs, bool $touched_ctrs ): void {
		$site_id = (int) $site['id'];
		$biz_id  = (int) $site['business_id'];
		$db      = Database::instance();

		// Link jobs whose request_key matches an existing lead (handles out-of-order arrival).
		if ( $touched_jobs || ! empty( $touched_leads ) ) {
			$db->query(
				'UPDATE app_jobs j
				 JOIN app_leads l ON l.site_id = j.site_id AND l.entity_key = j.request_key
				 SET j.lead_id = l.id
				 WHERE j.site_id = ? AND j.lead_id IS NULL AND j.request_key IS NOT NULL',
				array( $site_id )
			);
		}

		// Link contracts to origin_request_key or first attributed lead of the same client_key.
		if ( $touched_ctrs || ! empty( $touched_leads ) ) {
			$db->query(
				'UPDATE app_contracts c
				 JOIN app_leads l ON l.site_id = c.site_id AND l.entity_key = c.origin_request_key
				 SET c.lead_id = l.id
				 WHERE c.site_id = ? AND c.lead_id IS NULL AND c.origin_request_key IS NOT NULL',
				array( $site_id )
			);
			$db->query(
				'UPDATE app_contracts c
				 SET c.lead_id = (
					SELECT l.id FROM app_leads l
					WHERE l.site_id = c.site_id AND l.client_key = c.client_key AND l.deleted = 0
					ORDER BY l.received_at ASC LIMIT 1
				 )
				 WHERE c.site_id = ? AND c.lead_id IS NULL AND c.client_key IS NOT NULL',
				array( $site_id )
			);
		}

		// Correlate touched leads and mirror phone leads to calls.
		if ( ! empty( $touched_leads ) ) {
			App_Lead_Matcher::match_batch( $site_id, $biz_id, $touched_leads );
		}

		// Refresh mirrored call revenues when jobs changed.
		if ( $touched_jobs ) {
			App_Lead_Matcher::refresh_call_revenues( $site_id );
		}
	}

	/**
	 * Validates and maps a lead object.
	 *
	 * @param mixed $lead        Raw lead payload.
	 * @param int   $fallback_id External id from key.
	 * @return array{row?:array<string,mixed>,error?:string}
	 */
	private static function validate_lead( $lead, int $fallback_id ): array {
		if ( ! is_array( $lead ) ) {
			return array( 'error' => 'field:lead' );
		}

		$contact_channel = sanitize_key( (string) ( $lead['contact_channel'] ?? '' ) );
		if ( ! in_array( $contact_channel, self::CONTACT_CHANNELS, true ) ) {
			return array( 'error' => 'field:lead.contact_channel' );
		}

		$status = sanitize_key( (string) ( $lead['status'] ?? '' ) );
		if ( ! in_array( $status, self::LEAD_STATUSES, true ) ) {
			return array( 'error' => 'field:lead.status' );
		}

		$outcome = null;
		if ( isset( $lead['outcome'] ) && null !== $lead['outcome'] && '' !== $lead['outcome'] ) {
			$outcome = sanitize_key( (string) $lead['outcome'] );
			if ( ! in_array( $outcome, self::LEAD_OUTCOMES, true ) ) {
				return array( 'error' => 'field:lead.outcome' );
			}
		}

		$created_at  = self::parse_iso( $lead['created_at'] ?? null );
		$received_at = self::parse_iso( $lead['received_at'] ?? ( $lead['created_at'] ?? null ) );
		if ( null === $created_at || null === $received_at ) {
			return array( 'error' => 'field:lead.created_at' );
		}

		$source       = self::code_label( $lead['source'] ?? null );
		$outcome_rsn  = self::code_label( $lead['outcome_reason'] ?? null );
		$trade        = self::code_label( $lead['trade'] ?? null );
		$capability   = self::code_label( $lead['capability'] ?? null );
		$intervention = self::code_label( $lead['intervention_type'] ?? null );
		$priority     = self::code_label( $lead['priority'] ?? null );
		$area         = is_array( $lead['area'] ?? null ) ? $lead['area'] : array();
		$contact      = is_array( $lead['contact'] ?? null ) ? $lead['contact'] : array();
		$attr         = is_array( $lead['attribution'] ?? null ) ? $lead['attribution'] : array();

		$phone_hmac = self::hex64( $contact['phone_hmac'] ?? null );
		$email_hmac = self::hex64( $contact['email_hmac'] ?? null );
		$vid_raw    = strtolower( trim( (string) ( $attr['ovc_vid'] ?? '' ) ) );
		$visitor_id = self::is_uuid( $vid_raw ) ? $vid_raw : null;

		$attr_clean = array(
			'gclid'        => self::text( $attr['gclid'] ?? null, 255 ),
			'gbraid'       => self::text( $attr['gbraid'] ?? null, 255 ),
			'wbraid'       => self::text( $attr['wbraid'] ?? null, 255 ),
			'utm_source'   => self::text( $attr['utm_source'] ?? null, 120 ),
			'utm_medium'   => self::text( $attr['utm_medium'] ?? null, 120 ),
			'utm_campaign' => self::text( $attr['utm_campaign'] ?? null, 190 ),
			'utm_term'     => self::text( $attr['utm_term'] ?? null, 190 ),
			'utm_content'  => self::text( $attr['utm_content'] ?? null, 190 ),
			'referrer'     => self::url( $attr['referrer'] ?? null ),
			'landing_page' => self::url( $attr['landing_page'] ?? null ),
		);

		return array(
			'row' => array(
				'external_id'        => self::positive_int( $lead['id'] ?? null ) ?? $fallback_id,
				'created_at'         => $created_at,
				'received_at'        => $received_at,
				'decided_at'         => self::parse_iso( $lead['decided_at'] ?? null ),
				'callback_at'        => self::parse_iso( $lead['callback_at'] ?? null ),
				'contact_channel'    => $contact_channel,
				'source_code'        => $source[0],
				'source_label'       => $source[1],
				'status'             => $status,
				'outcome'            => $outcome,
				'outcome_code'       => $outcome_rsn[0],
				'outcome_label'      => $outcome_rsn[1],
				'trade_code'         => $trade[0],
				'trade_label'        => $trade[1],
				'capability_code'    => $capability[0],
				'capability_label'   => $capability[1],
				'intervention_code'  => $intervention[0],
				'intervention_label' => $intervention[1],
				'priority_code'      => null !== $priority[0] ? mb_substr( $priority[0], 0, 40 ) : null,
				'priority_label'     => null !== $priority[1] ? mb_substr( $priority[1], 0, 100 ) : null,
				'locality'           => self::text( $area['locality'] ?? null, 100 ),
				'county'             => self::text( $area['county'] ?? null, 64 ),
				'client_key'         => self::entity_ref( $lead['client_key'] ?? null ),
				'returning_client'   => ! empty( $lead['returning_client'] ) ? 1 : 0,
				'phone_hmac'         => $phone_hmac,
				'email_hmac'         => $email_hmac,
				'gclid'              => $attr_clean['gclid'],
				'gbraid'             => $attr_clean['gbraid'],
				'wbraid'             => $attr_clean['wbraid'],
				'utm_source'         => $attr_clean['utm_source'],
				'utm_medium'         => $attr_clean['utm_medium'],
				'utm_campaign'       => $attr_clean['utm_campaign'],
				'utm_term'           => $attr_clean['utm_term'],
				'utm_content'        => $attr_clean['utm_content'],
				'referrer'           => $attr_clean['referrer'],
				'landing_page'       => $attr_clean['landing_page'],
				'visitor_id'         => $visitor_id,
			),
		);
	}

	/**
	 * Validates and maps a job object.
	 *
	 * @param mixed $job         Raw job payload.
	 * @param int   $fallback_id External id from key.
	 * @return array{row?:array<string,mixed>,error?:string}
	 */
	private static function validate_job( $job, int $fallback_id ): array {
		if ( ! is_array( $job ) ) {
			return array( 'error' => 'field:job' );
		}

		$status = sanitize_key( (string) ( $job['status'] ?? '' ) );
		if ( ! in_array( $status, self::JOB_STATUSES, true ) ) {
			return array( 'error' => 'field:job.status' );
		}

		$created_at = self::parse_iso( $job['created_at'] ?? null );
		if ( null === $created_at ) {
			return array( 'error' => 'field:job.created_at' );
		}

		$contact_channel = null;
		if ( isset( $job['contact_channel'] ) && null !== $job['contact_channel'] && '' !== $job['contact_channel'] ) {
			$contact_channel = sanitize_key( (string) $job['contact_channel'] );
			if ( ! in_array( $contact_channel, self::CONTACT_CHANNELS, true ) ) {
				return array( 'error' => 'field:job.contact_channel' );
			}
		}

		$source       = self::code_label( $job['source'] ?? null );
		$trade        = self::code_label( $job['trade'] ?? null );
		$intervention = self::code_label( $job['intervention_type'] ?? null );
		$priority     = self::code_label( $job['priority'] ?? null );
		$area         = is_array( $job['area'] ?? null ) ? $job['area'] : array();
		$flags        = is_array( $job['flags'] ?? null ) ? $job['flags'] : array();
		$timeline     = is_array( $job['timeline'] ?? null ) ? $job['timeline'] : array();
		$duration     = is_array( $job['duration_min'] ?? null ) ? $job['duration_min'] : array();
		$money        = is_array( $job['money'] ?? null ) ? $job['money'] : array();
		$estimate     = is_array( $money['estimate'] ?? null ) ? $money['estimate'] : null;
		$revenue      = is_array( $money['revenue'] ?? null ) ? $money['revenue'] : array();
		$costs        = is_array( $money['costs'] ?? null ) ? $money['costs'] : null;
		$invoice      = is_array( $job['invoice'] ?? null ) ? $job['invoice'] : array();

		$currency = strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', (string) ( $money['currency'] ?? 'RON' ) ), 0, 3 ) );
		if ( 3 !== strlen( $currency ) ) {
			$currency = 'RON';
		}

		$worker_type = isset( $flags['worker_type'] ) && is_string( $flags['worker_type'] ) ? sanitize_key( $flags['worker_type'] ) : null;
		if ( null !== $worker_type && ! in_array( $worker_type, array( 'collaborator', 'employee' ), true ) ) {
			$worker_type = null;
		}

		return array(
			'row' => array(
				'external_id'             => self::positive_int( $job['id'] ?? null ) ?? $fallback_id,
				'request_key'             => self::entity_ref( $job['request_key'] ?? null ),
				'parent_job_key'          => self::entity_ref( $job['parent_job_key'] ?? null ),
				'contract_key'            => self::entity_ref( $job['contract_key'] ?? null ),
				'client_key'              => self::entity_ref( $job['client_key'] ?? null ),
				'returning_client'        => ! empty( $job['returning_client'] ) ? 1 : 0,
				'company_key'             => self::entity_ref( $job['company_key'] ?? null ),
				'status'                  => $status,
				'contact_channel'         => $contact_channel,
				'source_code'             => $source[0],
				'source_label'            => $source[1],
				'is_subscriber'           => ! empty( $flags['subscriber'] ) ? 1 : 0,
				'is_warranty'             => ! empty( $flags['warranty'] ) ? 1 : 0,
				'warranty_paid_by_worker' => ! empty( $flags['warranty_paid_by_worker'] ) ? 1 : 0,
				'worker_type'             => $worker_type,
				'trade_code'              => $trade[0],
				'trade_label'             => $trade[1],
				'intervention_code'       => $intervention[0],
				'intervention_label'      => $intervention[1],
				'priority_code'           => null !== $priority[0] ? mb_substr( $priority[0], 0, 40 ) : null,
				'locality'                => self::text( $area['locality'] ?? null, 100 ),
				'county'                  => self::text( $area['county'] ?? null, 64 ),
				'created_at'              => $created_at,
				'scheduled_for'           => self::parse_iso( $job['scheduled_for'] ?? null ),
				'started_at'              => self::parse_iso( $timeline['started_at'] ?? null ),
				'arrived_at'              => self::parse_iso( $timeline['arrived_at'] ?? null ),
				'finished_at'             => self::parse_iso( $timeline['finished_at'] ?? null ),
				'invoiced_at'             => self::parse_iso( $timeline['invoiced_at'] ?? null ),
				'collected_at'            => self::parse_iso( $timeline['collected_at'] ?? null ),
				'settled_at'              => self::parse_iso( $timeline['settled_at'] ?? null ),
				'cancelled_at'            => self::parse_iso( $timeline['cancelled_at'] ?? null ),
				'duration_planned_min'    => isset( $duration['planned'] ) && is_numeric( $duration['planned'] ) ? absint( $duration['planned'] ) : null,
				'duration_actual_min'     => isset( $duration['actual'] ) && is_numeric( $duration['actual'] ) ? absint( $duration['actual'] ) : null,
				'currency'                => $currency,
				'vat_included'            => array_key_exists( 'vat_included', $money ) ? ( ! empty( $money['vat_included'] ) ? 1 : 0 ) : 1,
				'estimate_total'          => null !== $estimate ? self::money( $estimate['total'] ?? null ) : null,
				'revenue_labour'          => self::money( $revenue['labour'] ?? 0 ) ?? 0.0,
				'revenue_materials'       => self::money( $revenue['materials'] ?? 0 ) ?? 0.0,
				'revenue_extra'           => self::money( $revenue['extra'] ?? 0 ) ?? 0.0,
				'revenue_total'           => self::money( $revenue['total'] ?? 0 ) ?? 0.0,
				'cost_worker'             => null !== $costs ? self::money( $costs['worker'] ?? null ) : null,
				'cost_materials'          => null !== $costs ? self::money( $costs['materials'] ?? null ) : null,
				'margin'                  => array_key_exists( 'margin', $money ) ? self::money( $money['margin'] ) : null,
				'money_final'             => ! empty( $money['final'] ) ? 1 : 0,
				'invoice_issued'          => ! empty( $invoice['issued'] ) ? 1 : 0,
				'invoice_storno'          => ! empty( $invoice['storno'] ) ? 1 : 0,
				'invoice_external'        => ! empty( $invoice['external'] ) ? 1 : 0,
			),
		);
	}

	/**
	 * Validates and maps a contract object.
	 *
	 * @param mixed $contract    Raw contract payload.
	 * @param int   $fallback_id External id from key.
	 * @return array{row?:array<string,mixed>,error?:string}
	 */
	private static function validate_contract( $contract, int $fallback_id ): array {
		if ( ! is_array( $contract ) ) {
			return array( 'error' => 'field:contract' );
		}

		$status = sanitize_key( (string) ( $contract['status'] ?? '' ) );
		if ( ! in_array( $status, self::CONTRACT_STATUSES, true ) ) {
			return array( 'error' => 'field:contract.status' );
		}

		$freq     = self::code_label( $contract['frequency'] ?? null );
		$currency = strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', (string) ( $contract['currency'] ?? 'RON' ) ), 0, 3 ) );
		if ( 3 !== strlen( $currency ) ) {
			$currency = 'RON';
		}

		return array(
			'row' => array(
				'external_id'        => self::positive_int( $contract['id'] ?? null ) ?? $fallback_id,
				'client_key'         => self::entity_ref( $contract['client_key'] ?? null ),
				'origin_request_key' => self::entity_ref( $contract['origin_request_key'] ?? null ),
				'company_key'        => self::entity_ref( $contract['company_key'] ?? null ),
				'status'             => $status,
				'start_date'         => self::parse_date( $contract['start_date'] ?? null ),
				'end_date'           => self::parse_date( $contract['end_date'] ?? null ),
				'frequency_code'     => null !== $freq[0] ? mb_substr( $freq[0], 0, 40 ) : null,
				'frequency_label'    => null !== $freq[1] ? mb_substr( $freq[1], 0, 100 ) : null,
				'monthly_value'      => self::money( $contract['monthly_value'] ?? 0 ) ?? 0.0,
				'visit_cost'         => array_key_exists( 'visit_cost', $contract ) ? self::money( $contract['visit_cost'] ) : null,
				'visits_done'        => absint( $contract['visits_done'] ?? 0 ),
				'visit_costs_total'  => array_key_exists( 'visit_costs_total', $contract ) ? self::money( $contract['visit_costs_total'] ) : null,
				'currency'           => $currency,
				'created_at'         => self::parse_iso( $contract['created_at'] ?? null ),
			),
		);
	}

	/**
	 * Minimal required columns when inserting a tombstone for an unseen entity.
	 *
	 * @param string $type        Event type.
	 * @param string $occurred_at UTC datetime.
	 * @return array<string,mixed>
	 */
	private static function tombstone_defaults( string $type, string $occurred_at ): array {
		return match ( $type ) {
			'lead_upsert' => array(
				'created_at'      => $occurred_at,
				'received_at'     => $occurred_at,
				'contact_channel' => 'phone',
				'status'          => 'closed',
			),
			'job_upsert'  => array(
				'created_at' => $occurred_at,
				'status'     => 'cancelled',
			),
			default       => array(
				'status' => 'ended',
			),
		};
	}

	/**
	 * Parses occurred_at enforcing the 30-day or 730-day backfill window.
	 *
	 * @param mixed $value    Raw value.
	 * @param bool  $backfill Backfill mode.
	 * @return string|null UTC datetime.
	 */
	private static function parse_event_time( $value, bool $backfill ): ?string {
		$ts = self::to_timestamp( $value );
		if ( null === $ts ) {
			return null;
		}
		$max_past = ( $backfill ? self::BACKFILL_MAX_DAYS : 30 ) * 86400;
		if ( $ts > time() + 300 || $ts < time() - $max_past ) {
			return null;
		}
		return gmdate( 'Y-m-d H:i:s', $ts );
	}

	/**
	 * Parses an ISO 8601 datetime or unix timestamp into UTC Y-m-d H:i:s.
	 *
	 * @param mixed $value Value.
	 * @return string|null
	 */
	private static function parse_iso( $value ): ?string {
		$ts = self::to_timestamp( $value );
		return null === $ts ? null : gmdate( 'Y-m-d H:i:s', $ts );
	}

	/**
	 * Converts ISO 8601 / unix timestamp to unix seconds.
	 *
	 * @param mixed $value Value.
	 * @return int|null
	 */
	private static function to_timestamp( $value ): ?int {
		try {
			if ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) {
				return (int) $value;
			}
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return ( new DateTimeImmutable( trim( $value ), new DateTimeZone( 'UTC' ) ) )->getTimestamp();
			}
		} catch ( Exception $e ) {
			return null;
		}
		return null;
	}

	/**
	 * Parses a YYYY-MM-DD date.
	 *
	 * @param mixed $value Value.
	 * @return string|null
	 */
	private static function parse_date( $value ): ?string {
		if ( ! is_string( $value ) || ! preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/', trim( $value ), $m ) ) {
			return null;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? trim( $value ) : null;
	}

	/**
	 * Extracts {code, label} from a nomenclature object or plain string.
	 *
	 * @param mixed $value Raw value.
	 * @return array{0:?string,1:?string}
	 */
	private static function code_label( $value ): array {
		if ( is_array( $value ) ) {
			$code  = self::text( $value['code'] ?? null, 100 );
			$label = self::text( $value['label'] ?? null, 190 );
			return array( $code, $label ?? $code );
		}
		if ( is_string( $value ) ) {
			$clean = self::text( $value, 100 );
			return array( $clean, $clean );
		}
		return array( null, null );
	}

	/**
	 * Sanitizes an optional short text field.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $max   Max length.
	 * @return string|null
	 */
	private static function text( $value, int $max ): ?string {
		if ( ! is_scalar( $value ) ) {
			return null;
		}
		$clean = mb_substr( sanitize_text_field( (string) $value ), 0, $max );
		return '' === $clean ? null : $clean;
	}

	/**
	 * Validates an entity key reference (e.g. terenpro:tenant:client:123).
	 *
	 * @param mixed $value Raw value.
	 * @return string|null
	 */
	private static function entity_ref( $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$v = trim( $value );
		if ( '' === $v || strlen( $v ) > 120 || ! preg_match( '/^[a-z0-9:_.-]+$/i', $v ) ) {
			return null;
		}
		return $v;
	}

	/**
	 * Validates an HTTP(S) URL.
	 *
	 * @param mixed $value Raw value.
	 * @return string|null
	 */
	private static function url( $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$v = trim( $value );
		return '' !== $v && preg_match( '#^https?://#i', $v ) && false !== filter_var( $v, FILTER_VALIDATE_URL ) ? mb_substr( $v, 0, 500 ) : null;
	}

	/**
	 * Validates a 64-char lowercase hex hash.
	 *
	 * @param mixed $value Raw value.
	 * @return string|null
	 */
	private static function hex64( $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}
		$v = strtolower( trim( $value ) );
		return preg_match( '/^[a-f0-9]{64}$/', $v ) ? $v : null;
	}

	/**
	 * Validates a UUID.
	 *
	 * @param string $value Candidate.
	 * @return bool
	 */
	private static function is_uuid( string $value ): bool {
		return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value );
	}

	/**
	 * Parses a positive integer.
	 *
	 * @param mixed $value Raw value.
	 * @return int|null
	 */
	private static function positive_int( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value > 0 ? $value : null;
		}
		if ( is_string( $value ) && ctype_digit( $value ) ) {
			$i = (int) $value;
			return $i > 0 ? $i : null;
		}
		return null;
	}

	/**
	 * Parses a decimal money value.
	 *
	 * @param mixed $value Raw value.
	 * @return float|null
	 */
	private static function money( $value ): ?float {
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return null;
		}
		return round( (float) $value, 2 );
	}
}
