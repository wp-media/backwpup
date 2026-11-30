<?php
declare(strict_types=1);

namespace WPMedia\BackWPup\Log;

use WPMedia\BackWPup\EventManagement\SubscriberInterface;

/**
 * Lets a site move the log folder, for example outside the web root.
 */
class Subscriber implements SubscriberInterface {

	/**
	 * Returns an array of events this subscriber wants to listen to.
	 *
	 * @return array
	 */
	public static function get_subscribed_events(): array {
		return [
			// Every read of the setting goes through this core filter, so one hook covers them all.
			'site_option_backwpup_cfg_logfolder' => 'filter_log_folder',
		];
	}

	/**
	 * Applies the backwpup_log_folder filter to the log folder setting.
	 *
	 * @param mixed $log_folder Log folder setting, relative to wp-content or absolute.
	 *
	 * @return mixed The folder, with a trailing slash when the filter changed it.
	 */
	public function filter_log_folder( $log_folder ) {
		/**
		 * Filters the folder BackWPup writes job logs to.
		 *
		 * @param string $log_folder Absolute path, or a path relative to wp-content.
		 */
		$filtered = wpm_apply_filters_typed( 'string', 'backwpup_log_folder', (string) $log_folder );

		// An empty result would make the folder the filesystem root.
		if ( '' === trim( $filtered ) || $filtered === (string) $log_folder ) {
			return $log_folder;
		}

		return trailingslashit( $filtered );
	}
}
