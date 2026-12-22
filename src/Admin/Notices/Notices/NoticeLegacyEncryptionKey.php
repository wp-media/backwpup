<?php

declare(strict_types=1);

namespace WPMedia\BackWPup\Admin\Notices\Notices;

use Inpsyde\BackWPup\Notice\DismissibleNoticeOption;
use Inpsyde\BackWPup\Notice\NoticeMessage;
use Inpsyde\BackWPup\Notice\NoticeView;
use Inpsyde\BackWPup\Pro\Settings\EncryptionSettingUpdater;

/**
 * Admin notice warning that the stored symmetric encryption key is a legacy, shorter-than-AES-256
 * key, so every encrypted job will fail until a new 64-hex-character key is generated and saved.
 */
class NoticeLegacyEncryptionKey extends AbstractNotice {

	/**
	 * The unique ID for this notice.
	 */
	public const ID = 'notice_legacy_encryption_key';

	/**
	 * Constructor.
	 *
	 * @param NoticeView $view The view renderer for the notice.
	 */
	public function __construct( NoticeView $view ) {
		parent::__construct( $view, true );
	}

	/**
	 * Initialize the notice, registering a permanent per-user dismiss action, like the other
	 * dismissible notices in this plugin.
	 *
	 * @return void
	 */
	protected function init(): void {
		DismissibleNoticeOption::setup_actions( false, static::ID, 'backwpup_settings' );
	}

	/**
	 * Determine if the notice should be displayed: the user can manage settings, symmetric
	 * encryption is the configured type, and the stored key is not a valid 64-hex-character
	 * (32 byte, AES-256) key.
	 *
	 * @return bool
	 */
	protected function should_display(): bool {
		// Encryption is a Pro-only feature: EncryptionSettingUpdater doesn't exist in FREE.
		if ( ! \BackWPup::is_pro() ) {
			return false;
		}

		if ( ! parent::should_display() ) {
			return false;
		}

		if ( ! current_user_can( 'backwpup_settings' ) ) {
			return false;
		}

		if ( 'symmetric' !== get_site_option( EncryptionSettingUpdater::OPTION_ENCRYPTION_TYPE ) ) {
			return false;
		}

		$key = (string) get_site_option( EncryptionSettingUpdater::OPTION_SYMMETRIC_KEY, '' );
		if ( '' === $key ) {
			return false;
		}

		return ! ctype_xdigit( $key ) || 64 !== strlen( $key );
	}

	/**
	 * Render the notice as a warning.
	 *
	 * @param NoticeMessage $message The message to render.
	 *
	 * @return void
	 */
	protected function render( NoticeMessage $message ): void {
		$this->view->warning( $message, null );
	}

	/**
	 * Get the dismiss action URL for the notice.
	 *
	 * @return string|null
	 */
	protected function get_dismiss_action_url(): ?string {
		if ( ! $this->dismissible ) {
			return null;
		}

		return DismissibleNoticeOption::dismiss_action_url(
			self::ID,
			DismissibleNoticeOption::FOR_USER_FOR_GOOD_ACTION
		);
	}

	/**
	 * Build the message for the notice.
	 *
	 * @return NoticeMessage
	 */
	protected function message(): NoticeMessage {
		$notice_message               = new NoticeMessage( self::ID );
		$notice_message->dismissurl   = $this->get_dismiss_action_url();
		$notice_message->settings_url = network_admin_url( 'admin.php?page=backwpup' );
		return $notice_message;
	}
}
