<?php

declare(strict_types=1);

namespace WPMedia\BackWPup\Admin\Notices\Notices;

use Inpsyde\BackWPup\Notice\DismissibleNoticeOption;
use Inpsyde\BackWPup\Notice\NoticeMessage;
use Inpsyde\BackWPup\Notice\NoticeView;

/**
 * Admin notice warning that archive encryption is configured but BackWPup Pro is not active, so
 * new backups are stored without encryption instead of silently dropping the setting.
 */
class NoticeArchiveEncryptionDisabled extends AbstractNotice {

	/**
	 * The unique ID for this notice.
	 */
	public const ID = 'notice_archive_encryption_disabled';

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
	 * Determine if the notice should be displayed: the user can manage settings, archive
	 * encryption is configured, and BackWPup Pro (which the feature requires) is not active.
	 *
	 * @return bool
	 */
	protected function should_display(): bool {
		if ( class_exists( \BackWPup_Pro::class, false ) ) {
			return false;
		}

		if ( ! parent::should_display() ) {
			return false;
		}

		if ( ! current_user_can( 'backwpup_settings' ) ) {
			return false;
		}

		return (bool) get_site_option( 'backwpup_archiveencryption' );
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
		$notice_message             = new NoticeMessage( self::ID );
		$notice_message->dismissurl = $this->get_dismiss_action_url();
		return $notice_message;
	}
}
