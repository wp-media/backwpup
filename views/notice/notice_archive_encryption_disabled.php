<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<p class="notice-titre">⚠️ <?php esc_html_e( 'Archive encryption is disabled: BackWPup Pro is not active', 'backwpup' ); ?></p>
<a class="closeIt bwpup-ajax-close" href="<?php echo esc_url( $bind->dismissurl ); // phpcs:ignore ?>" data-bwpu-hide="notice_archive_encryption_disabled_notice"><span class="screen-reader-text"><?php esc_html_e( 'Dismiss', 'backwpup' ); ?></span></a>
<p>
	<?php
	esc_html_e(
		'Archive encryption is turned on, but it requires BackWPup Pro, which is not active. New backups will be stored without encryption until Pro is reactivated.',
		'backwpup'
	);
	?>
</p>
