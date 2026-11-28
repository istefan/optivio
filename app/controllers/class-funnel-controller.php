<?php
/**
 * OptiVio — Funnel & profitability dashboard for connected PHP apps (TerenPRO).
 *
 * @package   OptiVio
 * @author    Stefan Iftimie, founder Ahoi Digital SRL <https://www.ahoi.ro/>
 * @copyright 2026 Ahoi Digital SRL
 */

declare( strict_types = 1 );

namespace OptiVio\Controllers;

use OptiVio\Repositories\Settings_Repository;
use OptiVio\Security\Gate;
use OptiVio\Services\App_Analytics;

defined( 'OPTIVIO_ROOT' ) || exit;

/**
 * Funnel & profitability controller.
 */
final class Funnel_Controller extends Controller {

	/**
	 * Allowed periods in days.
	 */
	private const PERIODS = array( 7, 30, 90, 180, 365 );

	/**
	 * GET /funnel — full funnel & profitability view.
	 *
	 * @return void
	 */
	public function index(): void {
		$days  = absint( $this->request->query( 'days', 30 ) );
		$days  = in_array( $days, self::PERIODS, true ) ? $days : 30;
		$scope = Gate::scope_business_ids();
		$stats = new App_Analytics( $scope, $days );

		$this->render(
			'funnel/index',
			array(
				'page_title'    => 'Pâlnie & profitabilitate',
				'page_subtitle' => 'Solicitări, refuzuri, lucrări încasate, marjă, ROAS/POAS și MRR din aplicațiile conectate (TerenPRO)',
				'days'          => $days,
				'periods'       => self::PERIODS,
				'totals'        => $stats->totals(),
				'by_channel'    => $stats->by_channel(),
				'by_campaign'   => $stats->by_campaign(),
				'by_rejection'  => $stats->by_rejection(),
				'by_locality'   => $stats->by_locality(),
				'by_trade'      => $stats->by_trade(),
				'recent_leads'  => $stats->recent_leads(),
				'currency'      => (string) Settings_Repository::get( 'general.currency', 'RON' ),
			)
		);
	}
}
