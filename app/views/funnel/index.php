<?php
/**
 * OptiVio — Funnel & profitability view (TerenPRO / php_app data).
 *
 * @package   OptiVio
 * @author    Stefan Iftimie, founder Ahoi Digital SRL <https://www.ahoi.ro/>
 * @copyright 2026 Ahoi Digital SRL
 *
 * @var array $view View data.
 */

defined( 'OPTIVIO_ROOT' ) || exit;

use OptiVio\Repositories\Calls_Repository;
use OptiVio\Services\Attribution;

$ov_t        = (array) $view['totals'];
$ov_cur      = (string) $view['currency'];
$ov_days     = (int) $view['days'];
$ov_channels = Attribution::CHANNELS;
$ov_outcomes = Calls_Repository::OUTCOMES;
$ov_methods  = array(
	'attribution'        => 'Direct (UTM/gclid)',
	'visitor_id'         => 'Vizitator (ovc_vid)',
	'phone_click_window' => 'Click tel:',
	'contact_hash'       => 'Formular WP',
	'client_history'     => 'Client existent',
	'none'               => 'Neatribuit',
);
$ov_has_data = ( (int) $ov_t['leads_total'] > 0 || (int) $ov_t['jobs_total'] > 0 || (int) $ov_t['contracts_active'] > 0 );
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
	<div class="btn-group btn-group-sm" role="group" aria-label="Perioadă">
		<?php foreach ( (array) $view['periods'] as $ov_p ) : ?>
			<a class="btn <?php echo (int) $ov_p === $ov_days ? 'btn-dark' : 'btn-light'; ?>" href="<?php echo esc_url( ov_url( '/funnel?days=' . (int) $ov_p ) ); ?>"><?php echo esc_html( (int) $ov_p . ' zile' ); ?></a>
		<?php endforeach; ?>
	</div>
	<div class="d-flex gap-2">
		<?php ov_guide_button( 'terenpro', 'Conectare TerenPRO' ); ?>
		<a class="btn btn-sm btn-light" href="<?php echo esc_url( ov_url( '/sites' ) ); ?>"><i class="bi bi-hdd-network me-1" aria-hidden="true"></i>Site-uri & Connector</a>
	</div>
</div>

<?php if ( ! $ov_has_data ) : ?>
	<div class="ov-card">
		<div class="ov-empty">
			<i class="bi bi-funnel" aria-hidden="true"></i>
			<div class="ov-empty-title">Nu există încă date sincronizate din TerenPRO</div>
			<p class="mb-3">Adăugați un site de tip <strong>Aplicație PHP / TerenPRO</strong> în pagina afacerii, copiați Key ID și secretul în TerenPRO → Setări → Integrări → Optivio și trimiteți primele solicitări / lucrări.</p>
			<a class="btn btn-dark btn-sm" href="<?php echo esc_url( ov_url( '/sites' ) ); ?>">Deschide Site-uri & Connector</a>
		</div>
	</div>
<?php else : ?>
	<div class="row g-3 mb-3">
		<div class="col-6 col-xl-3">
			<div class="ov-card h-100">
				<div class="ov-kpi-label">Solicitări (curate)</div>
				<div class="ov-kpi-value"><?php echo esc_html( ov_number( (int) $ov_t['leads_clean'] ) ); ?></div>
				<div class="ov-cell-sub"><?php echo esc_html( sprintf( '%d acceptate (%.1f%%) · %d refuzate', (int) $ov_t['leads_accepted'], (float) $ov_t['accept_rate'], (int) $ov_t['leads_rejected'] ) ); ?></div>
			</div>
		</div>
		<div class="col-6 col-xl-3">
			<div class="ov-card h-100">
				<div class="ov-kpi-label">Lucrări încasate</div>
				<div class="ov-kpi-value"><?php echo esc_html( ov_number( (int) $ov_t['jobs_collected'] ) ); ?></div>
				<div class="ov-cell-sub"><?php echo esc_html( sprintf( '%d finalizate · %d garanții · %d anulate', (int) $ov_t['jobs_finished'], (int) $ov_t['jobs_warranties'], (int) $ov_t['jobs_cancelled'] ) ); ?></div>
			</div>
		</div>
		<div class="col-6 col-xl-3">
			<div class="ov-card h-100">
				<div class="ov-kpi-label">Venit încasat</div>
				<div class="ov-kpi-value"><?php echo esc_html( number_format( (float) $ov_t['revenue'], 0, ',', ' ' ) . ' ' . $ov_cur ); ?></div>
				<div class="ov-cell-sub">
					<?php if ( null !== $ov_t['margin'] ) : ?>
						<?php echo esc_html( 'Marjă: ' . number_format( (float) $ov_t['margin'], 0, ',', ' ' ) . ' ' . $ov_cur ); ?>
					<?php else : ?>
						TVA inclus · fără costuri transmise
					<?php endif; ?>
				</div>
			</div>
		</div>
		<div class="col-6 col-xl-3">
			<div class="ov-card h-100">
				<div class="ov-kpi-label">ROAS / MRR</div>
				<div class="ov-kpi-value">
					<?php echo esc_html( null !== $ov_t['roas'] ? number_format( (float) $ov_t['roas'], 2, ',', ' ' ) . '×' : ( (float) $ov_t['mrr'] > 0 ? number_format( (float) $ov_t['mrr'], 0, ',', ' ' ) . ' ' . $ov_cur : '—' ) ); ?>
				</div>
				<div class="ov-cell-sub">
					<?php
					$ov_sub = array();
					if ( null !== $ov_t['poas'] ) {
						$ov_sub[] = 'POAS ' . number_format( (float) $ov_t['poas'], 2, ',', ' ' ) . '×';
					}
					if ( null !== $ov_t['reaction_min'] ) {
						$ov_sub[] = 'Reacție ' . number_format( (float) $ov_t['reaction_min'], 1, ',', ' ' ) . ' min';
					}
					if ( (int) $ov_t['contracts_active'] > 0 ) {
						$ov_sub[] = sprintf( '%d contr. · %s %s/lună', (int) $ov_t['contracts_active'], number_format( (float) $ov_t['mrr'], 0, ',', ' ' ), $ov_cur );
					}
					echo esc_html( empty( $ov_sub ) ? 'Cost Ads: ' . number_format( (float) $ov_t['ads_cost'], 0, ',', ' ' ) . ' ' . $ov_cur : implode( ' · ', $ov_sub ) );
					?>
				</div>
			</div>
		</div>
	</div>

	<div class="row g-3 mb-3">
		<div class="col-12 col-xl-7">
			<div class="ov-card h-100">
				<div class="ov-card-header">
					<div>
						<h2 class="ov-card-title">Pâlnie pe canal</h2>
						<p class="ov-card-subtitle">Solicitări corelate determinist cu click-urile tel:, formularele și campaniile</p>
					</div>
				</div>
				<div class="table-responsive">
					<table class="table ov-table mb-0">
						<thead>
							<tr>
								<th scope="col">Canal</th>
								<th scope="col" class="text-end">Solicitări</th>
								<th scope="col" class="text-end">Acceptate</th>
								<th scope="col" class="text-end">Refuzate</th>
								<th scope="col" class="text-end">Lucrări</th>
								<th scope="col" class="text-end">Venit</th>
								<th scope="col" class="text-end">Marjă</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( (array) $view['by_channel'] as $ov_row ) : ?>
								<tr>
									<td><?php echo esc_html( $ov_channels[ $ov_row['channel'] ] ?? (string) $ov_row['channel'] ); ?></td>
									<td class="text-end"><?php echo esc_html( (string) (int) $ov_row['leads'] ); ?></td>
									<td class="text-end"><?php echo esc_html( (string) (int) $ov_row['accepted'] ); ?></td>
									<td class="text-end"><?php echo esc_html( (string) (int) $ov_row['rejected'] ); ?></td>
									<td class="text-end"><?php echo esc_html( (string) (int) $ov_row['collected_jobs'] ); ?></td>
									<td class="text-end"><?php echo esc_html( number_format( (float) $ov_row['revenue'], 0, ',', ' ' ) . ' ' . $ov_cur ); ?></td>
									<td class="text-end"><?php echo esc_html( null !== $ov_row['margin'] ? number_format( (float) $ov_row['margin'], 0, ',', ' ' ) . ' ' . $ov_cur : '—' ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</div>
		</div>

		<div class="col-12 col-xl-5">
			<div class="ov-card h-100">
				<div class="ov-card-header">
					<div>
						<h2 class="ov-card-title">Motive de refuz & pierderi</h2>
						<p class="ov-card-subtitle">Capacitate, zonă, tip lucrare, preț — semnale pentru Google Ads</p>
					</div>
				</div>
				<?php if ( empty( $view['by_rejection'] ) ) : ?>
					<p class="ov-cell-sub mb-0">Niciun refuz sau apel pierdut în această perioadă.</p>
				<?php else : ?>
					<div class="table-responsive">
						<table class="table ov-table mb-0">
							<thead>
								<tr>
									<th scope="col">Categorie</th>
									<th scope="col">Motiv TerenPRO</th>
									<th scope="col" class="text-end">Total</th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( (array) $view['by_rejection'] as $ov_r ) : ?>
									<tr>
										<td><span class="ov-badge"><?php echo esc_html( $ov_outcomes[ $ov_r['outcome'] ] ?? (string) $ov_r['outcome'] ); ?></span></td>
										<td><?php echo esc_html( (string) $ov_r['reason'] ); ?></td>
										<td class="text-end"><strong><?php echo esc_html( (string) (int) $ov_r['total'] ); ?></strong></td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				<?php endif; ?>
			</div>
		</div>
	</div>

	<div class="row g-3 mb-3">
		<div class="col-12 col-xl-6">
			<div class="ov-card h-100">
				<div class="ov-card-header">
					<h2 class="ov-card-title">Pe campanie</h2>
				</div>
				<div class="table-responsive">
					<table class="table ov-table mb-0">
						<thead>
							<tr>
								<th scope="col">Campanie</th>
								<th scope="col" class="text-end">Solicitări</th>
								<th scope="col" class="text-end">Acceptate</th>
								<th scope="col" class="text-end">Venit</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( (array) $view['by_campaign'] as $ov_row ) : ?>
								<tr>
									<td>
										<div class="ov-cell-main"><?php echo esc_html( (string) $ov_row['campaign'] ); ?></div>
										<div class="ov-cell-sub"><?php echo esc_html( $ov_channels[ $ov_row['channel'] ] ?? (string) $ov_row['channel'] ); ?></div>
									</td>
									<td class="text-end"><?php echo esc_html( (string) (int) $ov_row['leads'] ); ?></td>
									<td class="text-end"><?php echo esc_html( (string) (int) $ov_row['accepted'] ); ?></td>
									<td class="text-end"><?php echo esc_html( number_format( (float) $ov_row['revenue'], 0, ',', ' ' ) . ' ' . $ov_cur ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</div>
		</div>

		<div class="col-12 col-xl-6">
			<div class="ov-card h-100">
				<div class="ov-card-header">
					<h2 class="ov-card-title">Pe localitate & meserie</h2>
				</div>
				<div class="table-responsive">
					<table class="table ov-table mb-0">
						<thead>
							<tr>
								<th scope="col">Localitate</th>
								<th scope="col" class="text-end">Solicitări</th>
								<th scope="col" class="text-end">Refuz zonă</th>
								<th scope="col" class="text-end">Venit</th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( (array) $view['by_locality'] as $ov_row ) : ?>
								<tr>
									<td><?php echo esc_html( (string) $ov_row['locality'] . ( '' !== (string) $ov_row['county'] ? ', ' . $ov_row['county'] : '' ) ); ?></td>
									<td class="text-end"><?php echo esc_html( (string) (int) $ov_row['leads'] ); ?></td>
									<td class="text-end"><?php echo esc_html( (string) (int) $ov_row['rejected_area'] ); ?></td>
									<td class="text-end"><?php echo esc_html( number_format( (float) $ov_row['revenue'], 0, ',', ' ' ) . ' ' . $ov_cur ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</div>
		</div>
	</div>

	<div class="ov-card">
		<div class="ov-card-header">
			<div>
				<h2 class="ov-card-title">Solicitări recente sincronizate</h2>
				<p class="ov-card-subtitle">Fără date personale — doar atribuire, motiv, localitate și venit încasat</p>
			</div>
		</div>
		<div class="table-responsive">
			<table class="table ov-table mb-0">
				<thead>
					<tr>
						<th scope="col">Dată</th>
						<th scope="col">Canal / Sursă</th>
						<th scope="col">Atribuire</th>
						<th scope="col">Rezultat</th>
						<th scope="col">Meserie / Zonă</th>
						<th scope="col" class="text-end">Venit</th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( (array) $view['recent_leads'] as $ov_l ) : ?>
						<tr>
							<td class="ov-cell-sub"><?php echo esc_html( ov_datetime( $ov_l['received_at'] ) ); ?></td>
							<td>
								<div class="ov-cell-main"><?php echo esc_html( (string) ( $ov_l['source_label'] ?? $ov_l['contact_channel'] ) ); ?></div>
								<div class="ov-cell-sub"><?php echo esc_html( (string) $ov_l['business_name'] ); ?></div>
							</td>
							<td>
								<span class="ov-badge"><?php echo esc_html( $ov_channels[ $ov_l['channel'] ] ?? (string) $ov_l['channel'] ); ?></span>
								<div class="ov-cell-sub"><?php echo esc_html( ( $ov_methods[ $ov_l['match_method'] ] ?? (string) $ov_l['match_method'] ) . ( (int) $ov_l['match_confidence'] > 0 ? ' (' . (int) $ov_l['match_confidence'] . '%)' : '' ) ); ?></div>
							</td>
							<td>
								<?php if ( null !== $ov_l['outcome'] ) : ?>
									<span class="ov-badge <?php echo 'accepted' === $ov_l['outcome'] ? 'ov-badge-success' : ( 'missed' === $ov_l['outcome'] ? 'ov-badge-warning' : '' ); ?>"><?php echo esc_html( $ov_outcomes[ $ov_l['outcome'] ] ?? (string) $ov_l['outcome'] ); ?></span>
									<?php if ( ! empty( $ov_l['outcome_label'] ) ) : ?>
										<div class="ov-cell-sub"><?php echo esc_html( (string) $ov_l['outcome_label'] ); ?></div>
									<?php endif; ?>
								<?php else : ?>
									<span class="ov-badge"><?php echo esc_html( (string) $ov_l['status'] ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<div><?php echo esc_html( (string) ( $ov_l['trade_label'] ?? '—' ) ); ?></div>
								<div class="ov-cell-sub"><?php echo esc_html( (string) ( $ov_l['locality'] ?? '' ) ); ?></div>
							</td>
							<td class="text-end"><?php echo esc_html( (float) $ov_l['revenue'] > 0 ? number_format( (float) $ov_l['revenue'], 0, ',', ' ' ) . ' ' . $ov_cur : '—' ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	</div>
<?php endif; ?>
