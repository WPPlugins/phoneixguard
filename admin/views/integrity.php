<?php
/**
 * File integrity screen.
 *
 * @package PhoneixRise\PhoneixGuard
 */

use PhoneixRise\PhoneixGuard\Admin\Admin;
use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Core\Environment;
use PhoneixRise\PhoneixGuard\Core\Options;
use PhoneixRise\PhoneixGuard\Integrity\Scanner;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

$sw_settings = Options::settings();
$sw_p        = Scanner::progress();
$sw_return   = 'phoneixguard-integrity';
$sw_running  = 'running' === $sw_p['status'];
?>
<div class="sw-card sw-card--wide">
	<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-media-code" aria-hidden="true"></span><?php esc_html_e( 'File integrity monitoring', 'phoneixguard' ); ?></h2>
	<p><?php esc_html_e( 'When enabled, the connector calculates SHA-256 checksums of WordPress core, plugin and theme files and sends only file metadata (relative path, checksum, size, modification time and classification) to SiteWatcher. File contents are never transmitted. Files are never modified, quarantined or deleted.', 'phoneixguard' ); ?></p>
	<p class="description"><?php esc_html_e( 'SiteWatcher keeps the baseline: the first complete scan becomes the baseline, and later scans are compared with it to report added, changed and deleted files. Updates change files too, so re-baseline in SiteWatcher after updating. Results are a monitoring signal, not proof that the server is clean.', 'phoneixguard' ); ?></p>
	<p class="description"><?php esc_html_e( 'For text files (PHP, JavaScript, CSS, HTML and similar, up to 512 KB) the connector also keeps a short fingerprint of each line on this site, so it can report which line numbers changed. Only line numbers are sent, never the lines themselves. wp-config.php and other sensitive configuration files are never read line by line.', 'phoneixguard' ); ?></p>
	<p class="description"><?php esc_html_e( 'With integrity monitoring on, a read-only database check also runs daily and after each scan: it looks for script-like code in posts, pages, widgets and settings, and lists auto-loaded options, scheduled tasks and database tables. It sends locations, names, line numbers and a few setting values (site address, home address, registration and default role, active plugins and theme; the admin email only as a hash), never your content. You can turn this check off under Scope.', 'phoneixguard' ); ?></p>

	<?php if ( ! $sw_settings['integrity_enabled'] ) : ?>
		<?php Admin::form_open( 'integrity_consent', $sw_return ); ?>
			<input type="hidden" name="enable" value="1">
			<p><label><input type="checkbox" name="consent" value="1" required> <?php esc_html_e( 'I consent to file integrity monitoring of this site as described above.', 'phoneixguard' ); ?></label></p>
			<?php submit_button( __( 'Enable file integrity monitoring', 'phoneixguard' ), 'primary', 'submit', false ); ?>
		</form>
	<?php else : ?>
		<p>
			<?php echo Admin::badge( 'connected', __( 'Enabled', 'phoneixguard' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php
			/* translators: %s: date. */
			echo esc_html( sprintf( __( 'Consent given %s', 'phoneixguard' ), Util::human_time( (int) $sw_settings['integrity_consent_at'] ) ) );
			?>
		</p>
		<?php Admin::form_open( 'integrity_consent', $sw_return, 'sw-confirm-disable' ); ?>
			<input type="hidden" name="enable" value="0">
			<?php submit_button( __( 'Disable and delete local scan data', 'phoneixguard' ), 'delete', 'submit', false ); ?>
		</form>
	<?php endif; ?>
</div>

<?php if ( $sw_settings['integrity_enabled'] ) : ?>
	<div class="sw-card sw-card--wide">
		<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-search" aria-hidden="true"></span><?php esc_html_e( 'Scans', 'phoneixguard' ); ?></h2>
		<?php if ( ! Connection::is_connected() ) : ?>
			<div class="notice notice-warning inline"><p><?php esc_html_e( 'Scans require an active SiteWatcher connection.', 'phoneixguard' ); ?></p></div>
		<?php endif; ?>
		<?php
		if ( $sw_running ) {
			include PHONEIXGUARD_DIR . 'admin/views/partials/scan-live.php';
		}
		?>
		<table class="widefat striped sw-table">
			<tbody>
				<tr><th><?php esc_html_e( 'Baseline in SiteWatcher', 'phoneixguard' ); ?></th><td>
					<?php
					echo $sw_p['scans_completed'] > 0
						? esc_html__( 'Established by the first complete scan (re-baseline from the SiteWatcher dashboard)', 'phoneixguard' )
						: esc_html__( 'Not yet: the first complete scan becomes the baseline', 'phoneixguard' );
					?>
				</td></tr>
				<tr><th><?php esc_html_e( 'Current scan', 'phoneixguard' ); ?></th><td>
					<?php echo Admin::badge( (string) $sw_p['status'], (string) $sw_p['status'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php if ( $sw_running ) : ?>
						<?php esc_html_e( 'In progress (see above)', 'phoneixguard' ); ?>
					<?php elseif ( $sw_p['last_error'] ) : ?>
						<code><?php echo esc_html( (string) $sw_p['last_error'] ); ?></code>
					<?php endif; ?>
				</td></tr>
				<?php if ( $sw_p['last_scan'] ) : ?>
					<?php $sw_c = $sw_p['last_scan']['counts']; ?>
					<tr><th><?php esc_html_e( 'Last completed scan', 'phoneixguard' ); ?></th><td>
						<?php echo esc_html( Util::human_time( (int) $sw_p['last_scan']['finished_at'] ) ); ?>
						<ul class="sw-counts">
							<li><?php /* translators: %d */ echo esc_html( sprintf( __( 'Files checked: %d', 'phoneixguard' ), $sw_c['hashed'] ) ); ?></li>
							<li><?php /* translators: 1: added, 2: changed, 3: deleted */ echo esc_html( sprintf( __( 'Since the previous scan: %1$d added, %2$d changed, %3$d deleted', 'phoneixguard' ), $sw_c['added'], $sw_c['changed'], $sw_c['deleted'] ) ); ?></li>
							<li><?php /* translators: %d */ echo esc_html( sprintf( __( 'Executable files in uploads: %d', 'phoneixguard' ), $sw_c['upload_executable'] ) ); ?></li>
							<li><?php /* translators: 1: total, 2: size, 3: excluded, 4: unreadable, 5: links */ echo esc_html( sprintf( __( 'Skipped: %1$d (too large %2$d, excluded %3$d, unreadable %4$d, links outside WordPress %5$d)', 'phoneixguard' ), $sw_c['skipped'], $sw_c['size_limit'], $sw_c['excluded_path'], $sw_c['permission_denied'], $sw_c['symlink'] ) ); ?></li>
						</ul>
						<?php if ( ! empty( $sw_p['last_scan']['truncated'] ) ) : ?>
							<p class="description"><?php esc_html_e( 'The scan reached its file limit and was truncated.', 'phoneixguard' ); ?></p>
						<?php endif; ?>
						<p class="description"><?php esc_html_e( 'The authoritative comparison with the baseline, and any findings, are in SiteWatcher.', 'phoneixguard' ); ?></p>
					</td></tr>
				<?php endif; ?>
			</tbody>
		</table>

		<div class="sw-actions">
			<?php if ( $sw_running ) : ?>
				<?php Admin::form_open( 'integrity_cancel', $sw_return, 'sw-inline' ); ?>
					<?php submit_button( __( 'Cancel scan', 'phoneixguard' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php else : ?>
				<?php Admin::form_open( 'integrity_scan', $sw_return, 'sw-inline' ); ?>
					<?php submit_button( $sw_p['scans_completed'] > 0 ? __( 'Run scan now', 'phoneixguard' ) : __( 'Run first scan (baseline)', 'phoneixguard' ), 'primary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
			<?php if ( Environment::dashboard_url() ) : ?>
				<a class="button" href="<?php echo esc_url( Environment::dashboard_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Review changes / re-baseline in SiteWatcher', 'phoneixguard' ); ?></a>
			<?php endif; ?>
		</div>
	</div>

	<div class="sw-card sw-card--wide">
		<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-filter" aria-hidden="true"></span><?php esc_html_e( 'Scope', 'phoneixguard' ); ?></h2>
		<?php Admin::form_open( 'integrity_settings', $sw_return ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Monitored locations', 'phoneixguard' ); ?></th>
					<td><?php esc_html_e( 'WordPress root files (including wp-config.php and .htaccess as sensitive configuration), wp-admin, wp-includes, top-level wp-content files, must-use plugins, plugins and themes.', 'phoneixguard' ); ?></td>
				</tr>
				<tr>
					<th scope="row"><label for="sw-schedule"><?php esc_html_e( 'Schedule', 'phoneixguard' ); ?></label></th>
					<td><select id="sw-schedule" name="schedule">
						<option value="weekly" <?php selected( $sw_settings['integrity_schedule'], 'weekly' ); ?>><?php esc_html_e( 'Weekly scan', 'phoneixguard' ); ?></option>
						<option value="manual" <?php selected( $sw_settings['integrity_schedule'], 'manual' ); ?>><?php esc_html_e( 'Manual only', 'phoneixguard' ); ?></option>
					</select></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Database check', 'phoneixguard' ); ?></th>
					<td><label><input type="checkbox" name="database_watch" value="1" <?php checked( $sw_settings['database_watch'] ); ?>> <?php esc_html_e( 'Check the database for injected scripts, changed key settings and new options, scheduled tasks and tables (locations and names only).', 'phoneixguard' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Uploads', 'phoneixguard' ); ?></th>
					<td><label><input type="checkbox" name="uploads_exec" value="1" <?php checked( $sw_settings['integrity_uploads_exec'] ); ?>> <?php esc_html_e( 'Also look for executable PHP files in the uploads directory (metadata only; media files are not read).', 'phoneixguard' ); ?></label></td>
				</tr>
				<tr>
					<th scope="row"><label for="sw-maxkb"><?php esc_html_e( 'Maximum file size to hash (KB)', 'phoneixguard' ); ?></label></th>
					<td><input type="number" id="sw-maxkb" name="max_file_kb" min="64" max="10240" value="<?php echo esc_attr( (string) $sw_settings['integrity_max_file_kb'] ); ?>" class="small-text">
					<p class="description"><?php esc_html_e( 'Larger files are skipped and reported as skipped (size limit).', 'phoneixguard' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="sw-excl"><?php esc_html_e( 'Exclusions', 'phoneixguard' ); ?></label></th>
					<td>
						<textarea id="sw-excl" name="exclusions" rows="5" class="large-text code" placeholder="wp-content/plugins/example-plugin/cache"><?php echo esc_textarea( implode( "\n", (array) $sw_settings['integrity_exclusions'] ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'One path prefix per line, relative to the WordPress directory. Up to 50 entries.', 'phoneixguard' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Save scope', 'phoneixguard' ) ); ?>
		</form>
	</div>
<?php endif; ?>
