<?php
/**
 * Tools > Draw Winner: pick a random prize-draw entry from the
 * Contact Form 7 submissions saved by CFDB7 (table {prefix}db7_forms).
 *
 * An entry counts when:
 * - its "draw" field is truthy (the tickbox was ticked),
 * - it was submitted within the chosen month (site timezone),
 * - it has an email address. Each email is entered once, using its
 *   earliest entry in the month, however many times it was submitted.
 *
 * @package no9
 */

/**
 * Register the draw month setting (format YYYY-MM).
 */
function no9_draw_register_settings() {
	register_setting(
		'no9_draw_winner',
		'no9_draw_month',
		array(
			'type'              => 'string',
			'description'       => __( 'Month whose entries are included in the prize draw (YYYY-MM).', 'no9' ),
			'sanitize_callback' => 'no9_draw_sanitize_month',
			'default'           => '',
		)
	);
}
add_action( 'admin_init', 'no9_draw_register_settings' );

/**
 * Sanitize a YYYY-MM month, falling back to the current month.
 *
 * @param mixed $value Raw value.
 * @return string
 */
function no9_draw_sanitize_month( $value ) {
	$value = is_string( $value ) ? trim( $value ) : '';

	if ( preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $value ) ) {
		return $value;
	}

	return wp_date( 'Y-m' );
}

/**
 * The month currently set for the draw (YYYY-MM).
 *
 * @return string
 */
function no9_draw_get_month() {
	return no9_draw_sanitize_month( get_option( 'no9_draw_month', '' ) );
}

/**
 * Add Tools > Draw Winner.
 */
function no9_draw_add_page() {
	add_management_page(
		__( 'Draw Winner', 'no9' ),
		__( 'Draw Winner', 'no9' ),
		'manage_options',
		'no9-draw-winner',
		'no9_draw_render_page'
	);
}
add_action( 'admin_menu', 'no9_draw_add_page' );

/**
 * Whether a submitted field value is truthy. CF7 tickboxes are saved as
 * arrays: array( '1' ) when ticked, array() when not.
 *
 * @param mixed $value Field value.
 * @return bool
 */
function no9_draw_is_truthy( $value ) {
	if ( is_array( $value ) ) {
		return ! empty( array_filter( $value ) );
	}

	return ! empty( $value );
}

/**
 * Collect the entries for a month.
 *
 * @param string $month YYYY-MM.
 * @return array|WP_Error {
 *     @type int   $in_month Submissions made in the month.
 *     @type int   $opted_in Of those, submissions with "draw" ticked.
 *     @type array $eligible One entry per unique email: form_id, form_post_id, form_date, email.
 * }
 */
function no9_draw_get_entries( $month ) {
	global $wpdb;

	$table = $wpdb->prefix . 'db7_forms';

	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
		return new WP_Error( 'no9_draw_no_table', __( 'No saved submissions found. Is the Contact Form CFDB7 plugin active?', 'no9' ) );
	}

	// CFDB7 saves form_date in the site timezone, so compare in the site timezone too.
	$start = new DateTimeImmutable( $month . '-01 00:00:00', wp_timezone() );
	$end   = $start->modify( 'first day of next month' );

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is built from $wpdb->prefix.
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT form_id, form_post_id, form_value, form_date FROM {$table} WHERE form_date >= %s AND form_date < %s ORDER BY form_date ASC, form_id ASC",
			$start->format( 'Y-m-d H:i:s' ),
			$end->format( 'Y-m-d H:i:s' )
		)
	);

	$opted_in = 0;
	$eligible = array();

	foreach ( $rows as $row ) {
		$data = maybe_unserialize( $row->form_value );

		if ( ! is_array( $data ) || ! no9_draw_is_truthy( $data['draw'] ?? null ) ) {
			continue;
		}

		++$opted_in;

		$email = isset( $data['email'] ) && is_string( $data['email'] ) ? strtolower( trim( $data['email'] ) ) : '';

		// Skip entries with no email, and later repeats of an email already entered.
		if ( '' === $email || isset( $eligible[ $email ] ) ) {
			continue;
		}

		$eligible[ $email ] = array(
			'form_id'      => (int) $row->form_id,
			'form_post_id' => (int) $row->form_post_id,
			'form_date'    => $row->form_date,
			'email'        => $email,
		);
	}

	return array(
		'in_month' => count( $rows ),
		'opted_in' => $opted_in,
		'eligible' => array_values( $eligible ),
	);
}

/**
 * Render Tools > Draw Winner.
 */
function no9_draw_render_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$month   = no9_draw_get_month();
	$entries = no9_draw_get_entries( $month );
	$winner  = null;

	if ( isset( $_POST['no9_draw_submit'] ) && ! is_wp_error( $entries ) ) {
		check_admin_referer( 'no9_draw_winner' );

		if ( ! empty( $entries['eligible'] ) ) {
			$winner = $entries['eligible'][ random_int( 0, count( $entries['eligible'] ) - 1 ) ];
		}
	}

	$month_label = wp_date( 'F Y', ( new DateTimeImmutable( $month . '-01 12:00:00', wp_timezone() ) )->getTimestamp() );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Draw Winner', 'no9' ); ?></h1>

		<?php settings_errors(); ?>

		<h2><?php esc_html_e( 'Settings', 'no9' ); ?></h2>
		<form method="post" action="options.php">
			<?php settings_fields( 'no9_draw_winner' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="no9_draw_month"><?php esc_html_e( 'Draw month', 'no9' ); ?></label></th>
					<td>
						<input name="no9_draw_month" type="month" id="no9_draw_month" value="<?php echo esc_attr( $month ); ?>" required />
						<p class="description"><?php esc_html_e( 'Only entries submitted in this month are included. Entries from other months are ignored.', 'no9' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save Month', 'no9' ) ); ?>
		</form>

		<hr />

		<h2>
			<?php
			/* translators: %s: month and year, e.g. "November 2026". */
			printf( esc_html__( 'Entries for %s', 'no9' ), esc_html( $month_label ) );
			?>
		</h2>

		<?php if ( is_wp_error( $entries ) ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $entries->get_error_message() ); ?></p></div>
		<?php else : ?>
			<table class="widefat striped" style="max-width: 32rem;">
				<tbody>
					<tr>
						<td><?php esc_html_e( 'Submissions this month', 'no9' ); ?></td>
						<td><strong><?php echo esc_html( number_format_i18n( $entries['in_month'] ) ); ?></strong></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Entered the draw', 'no9' ); ?></td>
						<td><strong><?php echo esc_html( number_format_i18n( $entries['opted_in'] ) ); ?></strong></td>
					</tr>
					<tr>
						<td><?php esc_html_e( 'Eligible (one per email)', 'no9' ); ?></td>
						<td><strong><?php echo esc_html( number_format_i18n( count( $entries['eligible'] ) ) ); ?></strong></td>
					</tr>
				</tbody>
			</table>

			<?php if ( $winner ) : ?>
				<div class="notice notice-success inline" style="margin-top: 1.5em;">
					<p style="font-size: 1.2em;">
						<?php esc_html_e( 'Winner:', 'no9' ); ?>
						<strong><?php echo esc_html( $winner['email'] ); ?></strong>
					</p>
					<p>
						<?php
						printf(
							/* translators: 1: entry date, 2: link to the entry. */
							esc_html__( 'Entered %1$s. %2$s', 'no9' ),
							esc_html( mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $winner['form_date'] ) ),
							sprintf(
								'<a href="%s">%s</a>',
								esc_url(
									add_query_arg(
										array(
											'page' => 'cfdb7-list.php',
											'fid'  => $winner['form_post_id'],
											'ufid' => $winner['form_id'],
										),
										admin_url( 'admin.php' )
									)
								),
								esc_html__( 'View entry', 'no9' )
							)
						);
						?>
					</p>
				</div>
			<?php elseif ( isset( $_POST['no9_draw_submit'] ) ) : ?>
				<div class="notice notice-warning inline" style="margin-top: 1.5em;"><p><?php esc_html_e( 'There are no eligible entries for this month.', 'no9' ); ?></p></div>
			<?php endif; ?>

			<form method="post">
				<?php wp_nonce_field( 'no9_draw_winner' ); ?>
				<?php
				submit_button(
					$winner ? __( 'Draw Again', 'no9' ) : __( 'Draw Winner', 'no9' ),
					'primary large',
					'no9_draw_submit',
					true,
					empty( $entries['eligible'] ) ? array( 'disabled' => 'disabled' ) : array()
				);
				?>
			</form>
		<?php endif; ?>
	</div>
	<?php
}
