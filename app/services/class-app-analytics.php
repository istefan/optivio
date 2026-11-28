<?php
/**
 * OptiVio — Deterministic funnel & profitability analytics from connected PHP apps (TerenPRO).
 *
 * Aggregates app_leads, app_jobs, app_contracts and Google Ads spend (ads_hourly)
 * with zero AI calls (RULES R5).
 *
 * @package   OptiVio
 * @author    Stefan Iftimie, founder Ahoi Digital SRL <https://www.ahoi.ro/>
 * @copyright 2026 Ahoi Digital SRL
 */

declare( strict_types = 1 );

namespace OptiVio\Services;

use OptiVio\Core\Database;

defined( 'OPTIVIO_ROOT' ) || exit;

/**
 * Funnel & profitability analytics.
 */
final class App_Analytics {

	/**
	 * Business scope (null = all).
	 *
	 * @var array<int>|null
	 */
	private ?array $ids;

	/**
	 * Period in days.
	 *
	 * @var int
	 */
	private int $days;

	/**
	 * Constructor.
	 *
	 * @param array<int>|null $ids  Business ids.
	 * @param int             $days Period (1..365).
	 */
	public function __construct( ?array $ids, int $days ) {
		$this->ids  = $ids;
		$this->days = max( 1, min( 365, $days ) );
	}

	/**
	 * High-level KPI totals for the period.
	 *
	 * @return array<string,float|int|null>
	 */
	public function totals(): array {
		if ( $this->empty_scope() ) {
			return self::zero_totals();
		}

		$db = Database::instance();

		[ $lw, $lp ] = $this->scope_where( 'l.business_id', 'l.received_at' );
		$leads       = (array) $db->get_row(
			"SELECT COUNT(*) AS total,
				SUM(l.outcome IS NULL OR l.outcome <> 'spam') AS clean,
				SUM(l.outcome IS NOT NULL) AS decided,
				SUM(l.outcome = 'accepted') AS accepted,
				SUM(l.outcome LIKE 'rejected\\_%') AS rejected,
				SUM(l.outcome = 'missed') AS missed,
				SUM(l.match_method <> 'none') AS attributed
			 FROM app_leads l
			 WHERE l.deleted = 0 AND {$lw}",
			$lp
		);

		[ $jw, $jp ] = $this->scope_where( 'j.business_id', 'COALESCE(j.collected_at, j.finished_at, j.created_at)' );
		$jobs        = (array) $db->get_row(
			"SELECT COUNT(*) AS total,
				SUM(j.status <> 'cancelled' AND j.finished_at IS NOT NULL) AS finished,
				SUM(j.status IN ('collected','settled')) AS collected,
				SUM(j.is_warranty = 1) AS warranties,
				SUM(j.status = 'cancelled') AS cancelled,
				COALESCE(SUM(CASE WHEN j.status IN ('collected','settled') THEN j.revenue_total ELSE 0 END), 0) AS revenue,
				SUM(CASE WHEN j.status IN ('collected','settled') AND j.margin IS NOT NULL THEN j.margin ELSE NULL END) AS margin
			 FROM app_jobs j
			 WHERE j.deleted = 0 AND {$jw}",
			$jp
		);

		[ $cw, $cp ] = $this->scope_where_no_time( 'c.business_id' );
		$contracts   = (array) $db->get_row(
			"SELECT COUNT(*) AS active_count, COALESCE(SUM(c.monthly_value), 0) AS mrr
			 FROM app_contracts c
			 WHERE c.deleted = 0 AND c.status = 'active' AND {$cw}",
			$cp
		);

		[ $aw, $ap ] = $this->scope_where( 's.business_id', 'ah.stat_date' );
		$ads_cost    = (float) $db->get_var(
			"SELECT COALESCE(SUM(ah.cost_micros), 0) / 1000000
			 FROM ads_hourly ah
			 JOIN ads_campaigns ac ON ac.id = ah.campaign_id
			 JOIN sites s ON s.id = ac.site_id
			 WHERE {$aw}",
			$ap
		);

		$reaction_min = $this->median_reaction_minutes();

		$clean     = (int) ( $leads['clean'] ?? 0 );
		$decided   = (int) ( $leads['decided'] ?? 0 );
		$accepted  = (int) ( $leads['accepted'] ?? 0 );
		$collected = (int) ( $jobs['collected'] ?? 0 );
		$revenue   = round( (float) ( $jobs['revenue'] ?? 0 ), 2 );
		$margin    = null !== ( $jobs['margin'] ?? null ) ? round( (float) $jobs['margin'], 2 ) : null;
		$ads_cost  = round( $ads_cost, 2 );

		return array(
			'leads_total'       => (int) ( $leads['total'] ?? 0 ),
			'leads_clean'       => $clean,
			'leads_decided'     => $decided,
			'leads_accepted'    => $accepted,
			'leads_rejected'    => (int) ( $leads['rejected'] ?? 0 ),
			'leads_missed'      => (int) ( $leads['missed'] ?? 0 ),
			'leads_attributed'  => (int) ( $leads['attributed'] ?? 0 ),
			'accept_rate'       => $decided > 0 ? round( 100 * $accepted / $decided, 1 ) : 0.0,
			'reaction_min'      => $reaction_min,
			'jobs_total'        => (int) ( $jobs['total'] ?? 0 ),
			'jobs_finished'     => (int) ( $jobs['finished'] ?? 0 ),
			'jobs_collected'    => $collected,
			'jobs_warranties'   => (int) ( $jobs['warranties'] ?? 0 ),
			'jobs_cancelled'    => (int) ( $jobs['cancelled'] ?? 0 ),
			'revenue'           => $revenue,
			'margin'            => $margin,
			'ads_cost'          => $ads_cost,
			'roas'              => $ads_cost > 0 ? round( $revenue / $ads_cost, 2 ) : null,
			'poas'              => ( $ads_cost > 0 && null !== $margin ) ? round( ( $margin - $ads_cost ) / $ads_cost, 2 ) : null,
			'cost_per_lead'     => ( $ads_cost > 0 && $clean > 0 ) ? round( $ads_cost / $clean, 2 ) : null,
			'cost_per_accepted' => ( $ads_cost > 0 && $accepted > 0 ) ? round( $ads_cost / $accepted, 2 ) : null,
			'cost_per_job'      => ( $ads_cost > 0 && $collected > 0 ) ? round( $ads_cost / $collected, 2 ) : null,
			'contracts_active'  => (int) ( $contracts['active_count'] ?? 0 ),
			'mrr'               => round( (float) ( $contracts['mrr'] ?? 0 ), 2 ),
		);
	}

	/**
	 * Funnel breakdown by marketing channel.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function by_channel(): array {
		if ( $this->empty_scope() ) {
			return array();
		}
		[ $w, $p ] = $this->scope_where( 'l.business_id', 'l.received_at' );
		return Database::instance()->get_results(
			"SELECT l.channel,
				COUNT(DISTINCT l.id) AS leads,
				COUNT(DISTINCT CASE WHEN l.outcome = 'accepted' THEN l.id END) AS accepted,
				COUNT(DISTINCT CASE WHEN l.outcome LIKE 'rejected\\_%' THEN l.id END) AS rejected,
				COUNT(DISTINCT CASE WHEN j.status IN ('collected','settled') AND j.deleted = 0 THEN j.id END) AS collected_jobs,
				COALESCE(SUM(CASE WHEN j.status IN ('collected','settled') AND j.deleted = 0 THEN j.revenue_total ELSE 0 END), 0) AS revenue,
				SUM(CASE WHEN j.status IN ('collected','settled') AND j.deleted = 0 AND j.margin IS NOT NULL THEN j.margin ELSE NULL END) AS margin
			 FROM app_leads l
			 LEFT JOIN app_jobs j ON j.lead_id = l.id AND j.deleted = 0
			 WHERE l.deleted = 0 AND {$w}
			 GROUP BY l.channel
			 ORDER BY leads DESC",
			$p
		);
	}

	/**
	 * Breakdown by UTM campaign.
	 *
	 * @param int $limit Max rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function by_campaign( int $limit = 15 ): array {
		if ( $this->empty_scope() ) {
			return array();
		}
		[ $w, $p ] = $this->scope_where( 'l.business_id', 'l.received_at' );
		return Database::instance()->get_results(
			"SELECT COALESCE(NULLIF(l.utm_campaign, ''), '(fără campanie)') AS campaign,
				l.channel,
				COUNT(DISTINCT l.id) AS leads,
				COUNT(DISTINCT CASE WHEN l.outcome = 'accepted' THEN l.id END) AS accepted,
				COUNT(DISTINCT CASE WHEN l.outcome LIKE 'rejected\\_%' THEN l.id END) AS rejected,
				COALESCE(SUM(CASE WHEN j.status IN ('collected','settled') AND j.deleted = 0 THEN j.revenue_total ELSE 0 END), 0) AS revenue,
				SUM(CASE WHEN j.status IN ('collected','settled') AND j.deleted = 0 AND j.margin IS NOT NULL THEN j.margin ELSE NULL END) AS margin
			 FROM app_leads l
			 LEFT JOIN app_jobs j ON j.lead_id = l.id AND j.deleted = 0
			 WHERE l.deleted = 0 AND {$w}
			 GROUP BY campaign, l.channel
			 ORDER BY leads DESC
			 LIMIT " . max( 1, $limit ),
			$p
		);
	}

	/**
	 * Refusal & missed reasons breakdown.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function by_rejection(): array {
		if ( $this->empty_scope() ) {
			return array();
		}
		[ $w, $p ] = $this->scope_where( 'l.business_id', 'l.received_at' );
		return Database::instance()->get_results(
			"SELECT l.outcome,
				COALESCE(NULLIF(l.outcome_label, ''), NULLIF(l.outcome_code, ''), l.outcome) AS reason,
				COUNT(*) AS total
			 FROM app_leads l
			 WHERE l.deleted = 0 AND l.outcome IS NOT NULL AND l.outcome <> 'accepted' AND {$w}
			 GROUP BY l.outcome, reason
			 ORDER BY total DESC
			 LIMIT 15",
			$p
		);
	}

	/**
	 * Breakdown by locality (geo-targeting & rejected_area visibility).
	 *
	 * @param int $limit Max rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function by_locality( int $limit = 12 ): array {
		if ( $this->empty_scope() ) {
			return array();
		}
		[ $w, $p ] = $this->scope_where( 'l.business_id', 'l.received_at' );
		return Database::instance()->get_results(
			"SELECT COALESCE(NULLIF(l.locality, ''), '(nespecificat)') AS locality,
				COALESCE(NULLIF(l.county, ''), '') AS county,
				COUNT(DISTINCT l.id) AS leads,
				COUNT(DISTINCT CASE WHEN l.outcome = 'accepted' THEN l.id END) AS accepted,
				COUNT(DISTINCT CASE WHEN l.outcome = 'rejected_area' THEN l.id END) AS rejected_area,
				COALESCE(SUM(CASE WHEN j.status IN ('collected','settled') AND j.deleted = 0 THEN j.revenue_total ELSE 0 END), 0) AS revenue
			 FROM app_leads l
			 LEFT JOIN app_jobs j ON j.lead_id = l.id AND j.deleted = 0
			 WHERE l.deleted = 0 AND {$w}
			 GROUP BY locality, county
			 ORDER BY leads DESC
			 LIMIT " . max( 1, $limit ),
			$p
		);
	}

	/**
	 * Breakdown by trade / intervention type.
	 *
	 * @param int $limit Max rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function by_trade( int $limit = 12 ): array {
		if ( $this->empty_scope() ) {
			return array();
		}
		[ $w, $p ] = $this->scope_where( 'l.business_id', 'l.received_at' );
		return Database::instance()->get_results(
			"SELECT COALESCE(NULLIF(l.trade_label, ''), NULLIF(l.trade_code, ''), '(nespecificat)') AS trade,
				COUNT(DISTINCT l.id) AS leads,
				COUNT(DISTINCT CASE WHEN l.outcome = 'accepted' THEN l.id END) AS accepted,
				COUNT(DISTINCT CASE WHEN l.outcome = 'rejected_job_type' THEN l.id END) AS rejected_type,
				COALESCE(SUM(CASE WHEN j.status IN ('collected','settled') AND j.deleted = 0 THEN j.revenue_total ELSE 0 END), 0) AS revenue,
				SUM(CASE WHEN j.status IN ('collected','settled') AND j.deleted = 0 AND j.margin IS NOT NULL THEN j.margin ELSE NULL END) AS margin
			 FROM app_leads l
			 LEFT JOIN app_jobs j ON j.lead_id = l.id AND j.deleted = 0
			 WHERE l.deleted = 0 AND {$w}
			 GROUP BY trade
			 ORDER BY leads DESC
			 LIMIT " . max( 1, $limit ),
			$p
		);
	}

	/**
	 * Recent leads synced from connected PHP apps (no PII).
	 *
	 * @param int $limit Max rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function recent_leads( int $limit = 20 ): array {
		if ( $this->empty_scope() ) {
			return array();
		}
		[ $w, $p ] = $this->scope_where( 'l.business_id', 'l.received_at' );
		return Database::instance()->get_results(
			"SELECT l.id, l.received_at, l.contact_channel, l.source_label, l.status, l.outcome, l.outcome_label,
				l.trade_label, l.locality, l.channel, l.utm_campaign, l.match_method, l.match_confidence,
				b.name AS business_name,
				COALESCE((SELECT SUM(j.revenue_total) FROM app_jobs j WHERE j.lead_id = l.id AND j.deleted = 0 AND j.status IN ('collected','settled')), 0) AS revenue
			 FROM app_leads l
			 JOIN businesses b ON b.id = l.business_id
			 WHERE l.deleted = 0 AND {$w}
			 ORDER BY l.received_at DESC
			 LIMIT " . max( 1, $limit ),
			$p
		);
	}

	/**
	 * Median reaction time (decided_at - received_at) in minutes.
	 *
	 * @return float|null
	 */
	private function median_reaction_minutes(): ?float {
		[ $w, $p ] = $this->scope_where( 'l.business_id', 'l.received_at' );
		$diffs     = Database::instance()->get_col(
			"SELECT TIMESTAMPDIFF(SECOND, l.received_at, l.decided_at) AS sec
			 FROM app_leads l
			 WHERE l.deleted = 0 AND l.decided_at IS NOT NULL AND l.decided_at >= l.received_at AND {$w}
			 ORDER BY sec ASC",
			$p
		);
		$count = count( $diffs );
		if ( 0 === $count ) {
			return null;
		}
		$mid = intdiv( $count, 2 );
		$sec = 0 === $count % 2
			? ( ( (int) $diffs[ $mid - 1 ] + (int) $diffs[ $mid ] ) / 2 )
			: (int) $diffs[ $mid ];
		return round( $sec / 60, 1 );
	}

	/**
	 * Whether business scope is empty.
	 *
	 * @return bool
	 */
	private function empty_scope(): bool {
		return is_array( $this->ids ) && empty( $this->ids );
	}

	/**
	 * Builds a WHERE clause with business scope and time window.
	 *
	 * @param string $biz_col  Business id column.
	 * @param string $time_col Datetime/date column.
	 * @return array{0:string,1:array}
	 */
	private function scope_where( string $biz_col, string $time_col ): array {
		$where  = "{$time_col} >= UTC_TIMESTAMP() - INTERVAL ? DAY";
		$params = array( $this->days );
		if ( is_array( $this->ids ) ) {
			$where .= " AND {$biz_col} IN (" . Database::in_placeholders( $this->ids ) . ')';
			$params = array_merge( $params, $this->ids );
		}
		return array( $where, $params );
	}

	/**
	 * Builds a WHERE clause with business scope only.
	 *
	 * @param string $biz_col Business id column.
	 * @return array{0:string,1:array}
	 */
	private function scope_where_no_time( string $biz_col ): array {
		if ( is_array( $this->ids ) ) {
			return array( "{$biz_col} IN (" . Database::in_placeholders( $this->ids ) . ')', array_values( $this->ids ) );
		}
		return array( '1 = 1', array() );
	}

	/**
	 * Empty totals structure.
	 *
	 * @return array<string,float|int|null>
	 */
	private static function zero_totals(): array {
		return array(
			'leads_total'       => 0,
			'leads_clean'       => 0,
			'leads_decided'     => 0,
			'leads_accepted'    => 0,
			'leads_rejected'    => 0,
			'leads_missed'      => 0,
			'leads_attributed'  => 0,
			'accept_rate'       => 0.0,
			'reaction_min'      => null,
			'jobs_total'        => 0,
			'jobs_finished'     => 0,
			'jobs_collected'    => 0,
			'jobs_warranties'   => 0,
			'jobs_cancelled'    => 0,
			'revenue'           => 0.0,
			'margin'            => null,
			'ads_cost'          => 0.0,
			'roas'              => null,
			'poas'              => null,
			'cost_per_lead'     => null,
			'cost_per_accepted' => null,
			'cost_per_job'      => null,
			'contracts_active'  => 0,
			'mrr'               => 0.0,
		);
	}
}
