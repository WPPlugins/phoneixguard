<?php
/**
 * Connection screen.
 *
 * @package PhoneixRise\PhoneixGuard
 */

use PhoneixRise\PhoneixGuard\Admin\Admin;
use PhoneixRise\PhoneixGuard\Authentication\CredentialStore;
use PhoneixRise\PhoneixGuard\Connector\Connection;
use PhoneixRise\PhoneixGuard\Connector\Verification;
use PhoneixRise\PhoneixGuard\Core\Environment;
use PhoneixRise\PhoneixGuard\Support\Redactor;
use PhoneixRise\PhoneixGuard\Support\Util;

defined( 'ABSPATH' ) || exit;

$sw_conn   = Connection::get();
$sw_cred   = CredentialStore::status();
$sw_return = 'phoneixguard-connection';
$sw_paired = Connection::is_paired();
$sw_token  = Verification::token();
?>
<?php if ( ! empty( $sw_conn['last_error'] ) && Connection::CONNECTED !== $sw_conn['status'] ) : ?>
	<div class="notice notice-warning inline"><p>
		<strong><?php esc_html_e( 'Last error:', 'phoneixguard' ); ?></strong>
		<?php echo esc_html( (string) $sw_conn['last_error']['message'] ); ?>
		<em>(<?php echo esc_html( Util::human_time( (int) $sw_conn['last_error']['at'] ) ); ?>)</em>
	</p></div>
<?php endif; ?>

<?php if ( ! $sw_paired ) : ?>
	<div class="sw-card sw-card--wide">
		<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-admin-links" aria-hidden="true"></span><?php esc_html_e( 'Connect to SiteWatcher', 'phoneixguard' ); ?></h2>
		<ol>
			<li><?php esc_html_e( 'In SiteWatcher, add this website as a WordPress site and verify that you own it (DNS, file, or HTML meta tag; for the meta tag you can use step 1 below).', 'phoneixguard' ); ?></li>
			<li><?php esc_html_e( 'Open the site\'s Connector tab and generate a pairing code (valid for 15 minutes, single use).', 'phoneixguard' ); ?></li>
			<li><?php esc_html_e( 'Paste the code below and select Connect.', 'phoneixguard' ); ?></li>
		</ol>
		<p class="description">
			<?php
			/* translators: %s: site URL. */
			echo esc_html( sprintf( __( 'The website URL registered in SiteWatcher must match this address exactly (scheme, host and port): %s', 'phoneixguard' ), home_url( '/' ) ) );
			?>
		</p>
		<?php Admin::form_open( 'pair', $sw_return ); ?>
			<label for="sw-challenge"><strong><?php esc_html_e( 'Pairing code', 'phoneixguard' ); ?></strong></label><br>
			<input type="text" id="sw-challenge" name="challenge" class="regular-text code" autocomplete="off" spellcheck="false" required maxlength="100" placeholder="swp_…">
			<?php submit_button( __( 'Connect', 'phoneixguard' ), 'primary', 'submit', false ); ?>
		</form>
		<?php if ( Environment::dashboard_url() ) : ?>
			<p><a href="<?php echo esc_url( Environment::dashboard_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open the SiteWatcher dashboard', 'phoneixguard' ); ?></a></p>
		<?php endif; ?>
	</div>
<?php else : ?>
	<div class="sw-card sw-card--wide">
		<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-info-outline" aria-hidden="true"></span><?php esc_html_e( 'Connection details', 'phoneixguard' ); ?></h2>
		<table class="widefat striped sw-table">
			<tbody>
				<tr><th><?php esc_html_e( 'Status', 'phoneixguard' ); ?></th><td><?php echo Admin::badge( $sw_conn['status'], Connection::label( $sw_conn['status'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td></tr>
				<tr><th><?php esc_html_e( 'Organization', 'phoneixguard' ); ?></th><td><?php esc_html_e( 'Managed in the SiteWatcher dashboard', 'phoneixguard' ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Registered website', 'phoneixguard' ); ?></th><td><?php echo esc_html( home_url( '/' ) ); ?> <code><?php echo esc_html( Redactor::mask_id( (string) $sw_conn['site_id'] ) ); ?></code></td></tr>
				<tr><th><?php esc_html_e( 'Connector', 'phoneixguard' ); ?></th><td><code><?php echo esc_html( Redactor::mask_id( (string) $sw_conn['connector_id'] ) ); ?></code> · v<?php echo esc_html( PHONEIXGUARD_VERSION ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Credential', 'phoneixguard' ); ?></th><td>
					<?php
					if ( empty( $sw_cred['present'] ) ) {
						esc_html_e( 'Missing', 'phoneixguard' );
					} else {
						/* translators: %s: date stored. */
						echo esc_html( sprintf( __( 'Stored securely (issued %s)', 'phoneixguard' ), Util::human_time( (int) $sw_cred['stored_at'] ) ) );
						if ( ! empty( $sw_cred['rotation_pending'] ) ) {
							echo ' — ' . esc_html__( 'rotation confirmation pending', 'phoneixguard' );
						}
					}
					?>
				</td></tr>
				<tr><th><?php esc_html_e( 'Connected since', 'phoneixguard' ); ?></th><td><?php echo esc_html( Util::human_time( (int) $sw_conn['connected_at'] ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Last successful communication', 'phoneixguard' ); ?></th><td><?php echo esc_html( Util::human_time( (int) $sw_conn['last_success'] ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Last heartbeat', 'phoneixguard' ); ?></th><td><?php echo esc_html( Util::human_time( (int) $sw_conn['last_heartbeat'] ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Heartbeat interval', 'phoneixguard' ); ?></th><td>
					<?php
					/* translators: %d: minutes. */
					echo esc_html( sprintf( __( 'Every %d minutes', 'phoneixguard' ), (int) round( $sw_conn['heartbeat_interval'] / 60 ) ) );
					?>
				</td></tr>
			</tbody>
		</table>
		<div class="sw-actions">
			<?php Admin::form_open( 'test_connection', $sw_return, 'sw-inline' ); ?>
				<?php submit_button( __( 'Test connection', 'phoneixguard' ), 'secondary', 'submit', false ); ?>
			</form>
			<?php Admin::form_open( 'sync_now', $sw_return, 'sw-inline' ); ?>
				<?php submit_button( __( 'Sync now', 'phoneixguard' ), 'secondary', 'submit', false ); ?>
			</form>
		</div>
	</div>

	<div class="sw-card sw-card--wide">
		<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-update" aria-hidden="true"></span><?php esc_html_e( 'Rotate credential / re-pair', 'phoneixguard' ); ?></h2>
		<p><?php esc_html_e( 'Generate a new pairing code on the site\'s Connector tab in SiteWatcher and paste it here. The connector switches to a new credential and SiteWatcher revokes the old one. Use this if the status shows "Action required".', 'phoneixguard' ); ?></p>
		<?php Admin::form_open( 'pair', $sw_return ); ?>
			<input type="text" name="challenge" class="regular-text code" autocomplete="off" spellcheck="false" required maxlength="100" placeholder="swp_…" aria-label="<?php esc_attr_e( 'New pairing code', 'phoneixguard' ); ?>">
			<?php submit_button( __( 'Rotate credential', 'phoneixguard' ), 'secondary', 'submit', false ); ?>
		</form>
	</div>

	<div class="sw-card sw-card--wide sw-danger">
		<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-dismiss" aria-hidden="true"></span><?php esc_html_e( 'Disconnect', 'phoneixguard' ); ?></h2>
		<p><?php esc_html_e( 'Disconnecting here stops all monitoring and deletes the local credential, queue and integrity scan data. To also revoke the credential in SiteWatcher (immediately), use Disconnect on the site\'s Connector tab in the SiteWatcher dashboard. Monitoring history in SiteWatcher is not deleted.', 'phoneixguard' ); ?></p>
		<?php Admin::form_open( 'disconnect', $sw_return, 'sw-confirm-disconnect' ); ?>
			<label><input type="checkbox" name="confirm_disconnect" value="1" required> <?php esc_html_e( 'I understand that monitoring will stop.', 'phoneixguard' ); ?></label>
			<?php submit_button( __( 'Disconnect', 'phoneixguard' ), 'delete', 'submit', false ); ?>
		</form>
	</div>
<?php endif; ?>

<div class="sw-card sw-card--wide">
	<h2 class="sw-h"><span class="sw-h__icon dashicons dashicons-visibility" aria-hidden="true"></span><?php echo $sw_paired ? esc_html__( 'Ownership verification tag', 'phoneixguard' ) : esc_html__( 'Step 1 (optional): ownership verification tag', 'phoneixguard' ); ?></h2>
	<p><?php esc_html_e( 'If you chose the "HTML meta tag" verification method in SiteWatcher, paste the token (or the whole <meta> tag) here. The plugin adds it to your home page so SiteWatcher can verify ownership. You can remove it after verification.', 'phoneixguard' ); ?></p>
	<?php if ( '' !== $sw_token ) : ?>
		<p><?php esc_html_e( 'Currently published:', 'phoneixguard' ); ?> <code>&lt;meta name="<?php echo esc_html( Verification::META_NAME ); ?>" content="<?php echo esc_html( $sw_token ); ?>"&gt;</code></p>
	<?php endif; ?>
	<?php Admin::form_open( 'save_verification', $sw_return ); ?>
		<input type="text" name="verification_token" class="large-text code" autocomplete="off" spellcheck="false" maxlength="300" value="<?php echo esc_attr( $sw_token ); ?>" aria-label="<?php esc_attr_e( 'Verification token', 'phoneixguard' ); ?>">
		<p class="description"><?php esc_html_e( 'Leave empty and save to remove the tag. If you use a page cache, clear it before selecting Verify in SiteWatcher.', 'phoneixguard' ); ?></p>
		<?php submit_button( __( 'Save verification tag', 'phoneixguard' ), 'secondary', 'submit', false ); ?>
	</form>
</div>
