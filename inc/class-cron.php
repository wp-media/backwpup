<?php

use WPMedia\BackWPup\Plugin\Plugin;
use function Inpsyde\BackWPup\Infrastructure\Restore\maybe_cleanup_abandoned_restore;
/**
 * Class for BackWPup cron methods.
 */
class BackWPup_Cron {

	/**
	 * Lifetime of the session minted for a loopback request, in seconds.
	 */
	private const LOOPBACK_SESSION_LIFETIME = 900; // Fifteen minutes, so a loopback stalled in a busy PHP queue still arrives logged in.

	/**
	 * Run a cron task.
	 *
	 * @param string $arg Cron argument.
	 *
	 * @throws \Random\RandomException Exception.
	 */
	public static function run( $arg = 'restart' ) {
		if ( ! is_main_site( get_current_blog_id() ) ) {
			return;
		}

		if ( 'restart' === $arg ) {
			// Reschedule restart.
			wp_schedule_single_event( time() + 60, 'backwpup_cron', [ 'arg' => 'restart' ] );
			// Restart job if not working or a restart imitated.
			self::resume_scheduled_restart();

			return;
		}

		$arg = is_numeric( $arg ) ? abs( (int) $arg ) : 0;
		if ( ! $arg ) {
			return;
		}

		// Check that job exits.
		$jobids = BackWPup_Option::get_job_ids( 'activetype', 'wpcron' );
		if ( ! in_array( $arg, $jobids, true ) ) {
			return;
		}

		// Clear all events for this job.
		wp_clear_scheduled_hook( 'backwpup_cron', [ 'arg' => $arg ] );

		// Delay job start for 5-7 minutes if already another one is running.
		$job_object = BackWPup_Job::get_working_data();
		if ( $job_object ) {
			if ( $job_object->job['jobid'] !== $arg ) { // Only delay if different job.
				wp_schedule_single_event( time() + 300 + random_int( 0, 120 ), 'backwpup_cron', [ 'arg' => $arg ] );
			}

			return;
		}

		// Reschedule next job run.
		$cron_next = self::cron_next( BackWPup_Option::get( $arg, 'cron' ) );
		wp_schedule_single_event( $cron_next, 'backwpup_cron', [ 'arg' => $arg ] );

		// Start job.
		self::start_scheduled_job( $arg );
	}

	/**
	 * Check Jobs worked and Cleanup logs and so on.
	 */
	public static function check_cleanup() {
		$job_object = BackWPup_Job::get_working_data();
		$log_folder = get_site_option( 'backwpup_cfg_logfolder' );
		$log_folder = BackWPup_File::get_absolute_path( $log_folder );

		// Check aborted jobs for longer than two hours, abort them courtly and send mail.
		if ( is_object( $job_object ) && ! empty( $job_object->logfile ) ) {
			$not_worked_time = microtime( true ) - $job_object->timestamp_last_update;
			if ( $not_worked_time > 3600 ) {
				$job_object->log(
					E_USER_ERROR,
					__( 'Aborted, because no progress for one hour!', 'backwpup' ),
					__FILE__,
					__LINE__
				);
				$running_file = BackWPup::get_plugin_data( 'running_file' );
				if ( file_exists( $running_file ) ) {
					wp_delete_file( $running_file );
				}
				$job_object->update_working_data();
			}
		}

		/**
		 * Filter whether BackWPup will compress logs or not.
		 *
		 * @param bool $log_compress Whether the logs will be compressed or not.
		 */
		$log_compress = wpm_apply_filters_typed(
			'boolean',
			'backwpup_gz_logs',
			(bool) get_site_option( 'backwpup_cfg_gzlogs' )
		);
		// Compress not compressed logs.
		if (
			is_readable( $log_folder ) &&
			function_exists( 'gzopen' ) &&
			$log_compress &&
			! is_object( $job_object )
		) {
			// Compress old not compressed logs.
			try {
				$dir = new BackWPup_Directory( $log_folder );

				$jobids = BackWPup_Option::get_job_ids();

				foreach ( $dir as $file ) {
					if ( $file->isWritable() && '.html' === substr( $file->getFilename(), -5 ) ) {
						$compress = new BackWPup_Create_Archive( $file->getPathname() . '.gz' );
						if ( $compress->add_file( $file->getPathname() ) ) {
							wp_delete_file( $file->getPathname() );
							// Change last logfile in jobs.
							foreach ( $jobids as $jobid ) {
								$job_logfile = BackWPup_Option::get( $jobid, 'logfile' );
								if ( ! empty( $job_logfile ) && $job_logfile === $file->getPathname() ) {
									BackWPup_Option::update( $jobid, 'logfile', $file->getPathname() . '.gz' );
								}
							}
						}
						$compress->close();
						unset( $compress );
					}
				}
			} catch ( UnexpectedValueException $e ) {
				$job_object->log(
					sprintf(
						// translators: %s: Error message.
						__( 'Could not open path: %s', 'backwpup' ),
						$e->getMessage()
					),
					E_USER_WARNING
				);
			}
		}

		// Jobs cleanings.
		if ( ! $job_object ) {
			// Remove restart cron.
			wp_clear_scheduled_hook( 'backwpup_cron', [ 'arg' => 'restart' ] );
			// Temp cleanup.
			BackWPup_Job::clean_temp_folder();
		}

		// Sweep and clean up any abandoned restore working directory (Restore module owns the logic).
		if ( function_exists( 'Inpsyde\BackWPup\Infrastructure\Restore\maybe_cleanup_abandoned_restore' ) ) {
			maybe_cleanup_abandoned_restore();
		}

		// Check scheduling jobs that not found will removed because there are single scheduled.
		$activejobs = BackWPup_Option::get_job_ids( 'activetype', 'wpcron' );

		foreach ( $activejobs as $jobid ) {
			$cron_next = wp_next_scheduled( 'backwpup_cron', [ 'arg' => $jobid ] );
			if ( ! $cron_next || $cron_next < time() ) {
				wp_clear_scheduled_hook( 'backwpup_cron', [ 'arg' => $jobid ] );
				$cron_next = self::cron_next( BackWPup_Option::get( $jobid, 'cron' ) );
				wp_schedule_single_event( $cron_next, 'backwpup_cron', [ 'arg' => $jobid ] );
			}
		}
	}

	/**
	 * Start a BackWPup job. Isolated so tests can observe dispatch without
	 * actually running a job.
	 *
	 * @param string $run   Run type.
	 * @param int    $jobid Job ID, or 0 when not applicable to the run type.
	 */
	protected static function start_job( string $run, int $jobid = 0 ): void {
		BackWPup_Job::start_http( $run, $jobid );
	}

	/**
	 * Send the response headers used for every wp-cron.php-triggered job
	 * dispatch, whether the request came from the HTTP entry point or was
	 * fired in-process from a due scheduled event.
	 */
	private static function send_job_run_headers(): void {
		if ( PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close();
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=' . get_bloginfo( 'charset' ), true );
			header( 'X-Robots-Tag: noindex, nofollow', true );
		}
		nocache_headers();
	}

	/**
	 * Restart the currently working job when it is missing, stalled, or not
	 * actually running.
	 */
	private static function resume_working_job(): void {
		$job_object = BackWPup_Job::get_working_data();
		// Restart if cannot find job.
		if ( ! $job_object ) {
			static::start_job( 'restart' );

			return;
		}
		// Restart job if not working or a restart wished.
		$not_worked_time = microtime( true ) - $job_object->timestamp_last_update;
		if ( ! $job_object->pid || $not_worked_time > 300 ) {
			static::start_job( 'restart' );
		}
	}

	/**
	 * Resume the scheduled restart check without reading request data.
	 *
	 * This is the internal counterpart of the HTTP 'restart' run type
	 * handled by self::cron_active(). It is called in-process by self::run()
	 * and must never read $_GET / $_POST.
	 */
	private static function resume_scheduled_restart(): void {
		if ( ! wp_doing_cron() ) {
			return;
		}

		self::send_job_run_headers();
		self::resume_working_job();
	}

	/**
	 * Start a scheduled BackWPup job for the given job ID.
	 *
	 * This is the only legitimate producer of the 'cronrun' run type. It is
	 * called in-process by self::run(), the 'backwpup_cron' WP-Cron hook
	 * callback, and must never read $_GET / $_POST: the authority to start
	 * the job comes from WordPress itself having fired a due scheduled
	 * event for it, not from anything in the current request.
	 *
	 * @param int $jobid Job ID.
	 */
	private static function start_scheduled_job( int $jobid ): void {
		if ( ! wp_doing_cron() ) {
			return;
		}

		if ( $jobid < 1 || ! BackWPup_Job::is_job_enabled( $jobid ) ) {
			return;
		}

		self::send_job_run_headers();
		static::start_job( 'cronrun', $jobid );
	}

	/**
	 * Start a job for the HTTP-triggered run types read from the current
	 * request (wp-cron.php?backwpup_run=...).
	 *
	 * @param array $args Job args array.
	 */
	public static function cron_active( $args = [] ) {
		// Only if cron active.
		if ( ! wp_doing_cron() ) {
			return;
		}

		if ( ! is_array( $args ) ) {
			$args = [];
		}

		$run   = filter_input( INPUT_GET, 'backwpup_run', FILTER_UNSAFE_RAW );
		$nonce = filter_input( INPUT_GET, '_nonce', FILTER_UNSAFE_RAW );
		$jobid = filter_input( INPUT_GET, 'jobid', FILTER_VALIDATE_INT );

		if ( null !== $run ) {
			$args['run'] = sanitize_text_field( $run );
		}

		if ( null !== $nonce ) {
			$args['nonce'] = sanitize_text_field( $nonce );
		}

		if ( null !== $jobid && false !== $jobid ) {
			$args['jobid'] = absint( $jobid );
		}

		$args = array_merge(
			[
				'run'   => '',
				'nonce' => '',
				'jobid' => 0,
			],
			$args
		);

		// 'cronrun' is dispatched in-process by run() only; never accept it from a request.
		if ( ! in_array(
			$args['run'],
			[ 'test', 'restart', 'runnow', 'runnowalt', 'runext' ],
			true
		) ) {
			return;
		}

		self::send_job_run_headers();

		// On test die for fast feedback.
		if ( 'test' === $args['run'] ) {
			exit( 'BackWPup test request' );
		}

		if ( 'restart' === $args['run'] ) {
			$job_object = BackWPup_Job::get_working_data();
			// Restart if cannot find job.
			if ( ! $job_object ) {
				static::start_job( 'restart' );

				return;
			}
			// Restart job if not working or a restart wished.
			$not_worked_time = microtime( true ) - $job_object->timestamp_last_update;
			if ( ! $job_object->pid || $not_worked_time > 300 ) {
				static::start_job( 'restart' );

				return;
			}
		}

		// Generate normal nonce.
		$nonce = substr( wp_hash( wp_nonce_tick() . 'backwpup_job_run-' . $args['run'], 'nonce' ), -12, 10 );
		// Special nonce on external start.
		if ( 'runext' === $args['run'] ) {
			$nonce = md5( get_site_option( 'backwpup_cfg_jobrunauthkey' ) . $args['jobid'] );

			// Fallback for old jobs not using hash.
			if ( preg_match( '/^[a-f0-9]{32}$/i', $args['nonce'] ) !== 1 ) {
				$nonce = get_site_option( 'backwpup_cfg_jobrunauthkey' );
			}
		}
		// Check nonce.
		if ( $nonce !== $args['nonce'] ) {
			return;
		}

		// Check runext is allowed.
		if ( 'runext' === $args['run'] ) {
			$should_continue = in_array( BackWPup_Option::get( $args['jobid'], 'activetype', '' ), [ 'link' ], true );
			/**
			 * Filter whether BackWPup will allow to start a job with links or not.
			 *
			 * @param bool $enable Enable starting job with external link for type "link", default is true if the activetype is link.
			 * @param array $args Job args array.
			 */
			$should_continue = wpm_apply_filters_typed(
				'boolean',
				'backwpup_allow_job_start_with_links',
				$should_continue,
				$args
			);
			// If we should not continue, return early.
			if ( ! $should_continue ) {
				return;
			}
		}

		// Run BackWPup job.
		static::start_job( $args['run'], (int) $args['jobid'] );
	}

	/**
	 * Get the local time timestamp of the next cron execution.
	 *
	 * @param string $cronstring Cron (* * * * *).
	 *
	 * @return int Timestamp.
	 */
	public static function cron_next( $cronstring ) {
		$cronstr   = [];
		$cron      = [];
		$cronarray = [];
		// Cron string.
		[$cronstr['minutes'], $cronstr['hours'], $cronstr['mday'], $cronstr['mon'], $cronstr['wday']] = explode(
			' ',
			trim( $cronstring ),
			5
		);

		// Make arrays from string.
		foreach ( $cronstr as $key => $value ) {
			if ( strstr( $value, ',' ) ) {
				$cronarray[ $key ] = explode( ',', $value );
			} else {
				$cronarray[ $key ] = [ 0 => $value ];
			}
		}

		// Make arrays complete with ranges and steps.
		foreach ( $cronarray as $cronarraykey => $cronarrayvalue ) {
			$cron[ $cronarraykey ] = [];

			foreach ( $cronarrayvalue as $value ) {
				// Steps.
				$step = 1;
				if ( strstr( $value, '/' ) ) {
					[$value, $step] = explode( '/', $value, 2 );
				}
				// Replace weekday 7 with 0 for sundays.
				if ( 'wday' === $cronarraykey ) {
					$value = str_replace( '7', '0', $value );
				}
				// Ranges.
				if ( strstr( $value, '-' ) ) {
					[$first, $last] = explode( '-', $value, 2 );
					if ( ! is_numeric( $first ) || ! is_numeric( $last ) || $last > 60 || $first > 60 ) { // Check.
						return PHP_INT_MAX;
					}
					if ( 'minutes' === $cronarraykey && $step < 5 ) { // Set step minimum to 5 min.
						$step = 5;
					}
					$range = [];

					for ( $i = $first; $i <= $last; $i = $i + $step ) {
						$range[] = $i;
					}
					$cron[ $cronarraykey ] = array_merge( $cron[ $cronarraykey ], $range );
				} elseif ( '*' === $value ) {
					$range = [];
					if ( 'minutes' === $cronarraykey ) {
						if ( $step < 10 ) { // Set step minimum to 5 min.
							$step = 10;
						}

						for ( $i = 0; $i <= 59; $i = $i + $step ) {
							$range[] = $i;
						}
					}
					if ( 'hours' === $cronarraykey ) {
						for ( $i = 0; $i <= 23; $i = $i + $step ) {
							$range[] = $i;
						}
					}
					if ( 'mday' === $cronarraykey ) {
						for ( $i = $step; $i <= 31; $i = $i + $step ) {
							$range[] = $i;
						}
					}
					if ( 'mon' === $cronarraykey ) {
						for ( $i = $step; $i <= 12; $i = $i + $step ) {
							$range[] = $i;
						}
					}
					if ( 'wday' === $cronarraykey ) {
						for ( $i = 0; $i <= 6; $i = $i + $step ) {
							$range[] = $i;
						}
					}
					$cron[ $cronarraykey ] = array_merge( $cron[ $cronarraykey ], $range );
				} else {
					if ( ! is_numeric( $value ) || (int) $value > 60 ) {
						return PHP_INT_MAX;
					}
					$cron[ $cronarraykey ] = array_merge( $cron[ $cronarraykey ], [ 0 => absint( $value ) ] );
				}
			}
		}

		// Generate years.
		$year = (int) gmdate( 'Y' );

		for ( $i = $year; $i < $year + 100; ++$i ) {
			$cron['year'][] = $i;
		}

		// Calc next timestamp.
		$current_time_object = current_datetime();
		$current_time        = $current_time_object->getTimestamp();

		foreach ( $cron['year'] as $year ) {
			foreach ( $cron['mon'] as $mon ) {
				foreach ( $cron['mday'] as $mday ) {
					// Get total days in a month.
					$days_in_month = cal_days_in_month( CAL_GREGORIAN, $mon, $year );
					/**
					 * Check if cron month day is greater than total days for that month
					 * and set month day to the total days for the new month.
					 */
					if ( $mday > $days_in_month ) {
						$mday           = $days_in_month;
						$cron['mday'][] = $mday;
					}

					if ( ! checkdate( $mon, $mday, $year ) ) {
						continue;
					}

					foreach ( $cron['hours'] as $hours ) {
						foreach ( $cron['minutes'] as $minutes ) {
							$time      = sprintf(
								'%04d-%02d-%02d %02d:%02d:00',
								$year,
								$mon,
								$mday,
								$hours,
								$minutes
							);
							$date      = new DateTimeImmutable( $time, wp_timezone() );
							$timestamp = $date->getTimestamp();

							if ( $timestamp && in_array(
								(int) $date->format( 'j' ),
								$cron['mday'],
								true
							) && in_array(
								(int) $date->format( 'w' ),
								$cron['wday'],
								true
							) && $timestamp > $current_time ) {
								/**
								 * Filters the next cron timestamp.
								 *
								 * @param int $timestamp The next cron timestamp.
								 */
								return wpm_apply_filters_typed( 'integer', 'backwpup_cron_next', $timestamp );
							}
						}
					}
				}
			}
		}

		return PHP_INT_MAX;
	}

	/**
	 * Get the basic cron expression.
	 *
	 * @param string     $basic_expression Basic expression.
	 * @param int|string $hours            Hours of the cron.
	 * @param int        $minutes          Minutes of the cron.
	 * @param int        $day_of_week      Day of the week default = 0.
	 * @param string     $day_of_month     Day of the month.
	 *
	 * @return string Cron expression.
	 * @throws InvalidArgumentException If the cron expression is unsupported.
	 */
	public static function get_basic_cron_expression( string $basic_expression, $hours = 0, int $minutes = 0, int $day_of_week = 0, string $day_of_month = '1' ): string {
		$cron = '';
		switch ( $basic_expression ) {
			case 'monthly':
				$cron = implode( ' ', [ $minutes, $hours, $day_of_month, '*', '*' ] );
				break;
			case 'weekly':
				$cron = implode( ' ', [ $minutes, $hours, '*', '*', $day_of_week ] );
				break;
			case 'daily':
				$cron = implode( ' ', [ $minutes, $hours, '*', '*', '*' ] );
				break;
			case 'hourly':
				$cron = implode( ' ', [ $minutes, '*', '*', '*', '*' ] );
				break;
		}
		return $cron;
	}

	/**
	 * Parse the cron expression to get the frequency and start time.
	 *
	 * @param string $cron_expression The cron expression.
	 *
	 * @return array An array containing the frequency and start time.
	 * @throws InvalidArgumentException If the cron expression is invalid or unsupported.
	 */
	public static function parse_cron_expression( string $cron_expression ): array {
		$parts = explode( ' ', $cron_expression );
		if ( 5 !== count( $parts ) ) {
			throw new InvalidArgumentException( 'Invalid cron expression' );
		}

		list($minutes, $hours, $day_of_month, $month, $day_of_week) = $parts;

		$montly_expr = [
			'1'   => [ '*' => 'first-day' ],
			'1-7' => [
				'1' => 'first-monday',
				'0' => 'first-sunday',
			],
		];

		$frequency         = '';
		$weekly_start_day  = '';
		$monthly_start_day = $day_of_month;
		$hourly_start_time = 0;

		if ( '*' !== $day_of_month && 0 < $day_of_month && '*' === $month && '*' === $day_of_week ) {
			$frequency = 'monthly';
		} elseif ( in_array( $day_of_month, array_keys( $montly_expr ) ) && '*' === $month && in_array( $day_of_week, array_keys( $montly_expr[ $day_of_month ] ) ) ) { // phpcs:ignore WordPress.PHP.StrictInArray.MissingTrueStrict
			$frequency         = 'monthly';
			$monthly_start_day = $montly_expr[ $day_of_month ][ $day_of_week ];
		} elseif ( '*' === $day_of_month && '*' === $month && '*' !== $day_of_week ) {
			$frequency        = 'weekly';
			$weekly_start_day = (int) $day_of_week;
		} elseif ( '*' === $day_of_month && '*' === $month && '*' === $day_of_week && '*' !== $hours ) {
			$frequency = 'daily';
		} elseif ( '*' === $day_of_month && '*' === $month && '*' === $day_of_week && '*' === $hours ) {
			$frequency         = 'hourly';
			$hourly_start_time = $minutes;
		} else {
			throw new InvalidArgumentException( 'Unsupported cron expression' );
		}

		$start_time = sprintf( '%02d:%02d', $hours, $minutes );

		return [
			'frequency'         => $frequency,
			'start_time'        => $start_time,
			'hourly_start_time' => $hourly_start_time,
			'monthly_start_day' => $monthly_start_day,
			'weekly_start_day'  => $weekly_start_day,
		];
	}

	/**
	 * Re-evaluates and reschedules the default BackWPup cron jobs for file and database backups.
	 *
	 * This function performs the following steps:
	 * 1. Retrieves the default job IDs for file and database backups.
	 * 2. Disables the current scheduled cron for the file backup job.
	 * 3. If the file backup job is active and uses 'wpcron', it reschedules the job.
	 * 4. Disables the current scheduled cron for the database backup job.
	 * 5. If the database backup job is active and uses 'wpcron', it reschedules the job.
	 *
	 * @deprecated 5.3 Not used anymore
	 * @return int|false The timestamp of the next cron job, or false if the job is not active.
	 */
	public static function re_evaluate_cron_jobs() {
		// Retrieve the default job IDs for verification and scheduling.
		$default_file_job_id     = get_site_option( Plugin::FILES_JOB_ID, false );
		$default_database_job_id = get_site_option( Plugin::DATABASE_JOB_ID, false );

		if ( ! $default_file_job_id || ! $default_database_job_id ) {
			return false;
		}

		// Disable the default file backup cron.
		wp_clear_scheduled_hook( 'backwpup_cron', [ 'arg' => $default_file_job_id ] );

		// If the job is active, reschedule it.
		if ( 'wpcron' === BackWPup_Option::get( $default_file_job_id, 'activetype', '' ) ) {
			$cron_next = self::cron_next( BackWPup_Option::get( $default_file_job_id, 'cron' ) );
			wp_schedule_single_event( $cron_next, 'backwpup_cron', [ 'arg' => $default_file_job_id ] );
		}

		// Disable the default database backup cron.
		wp_clear_scheduled_hook( 'backwpup_cron', [ 'arg' => $default_database_job_id ] );

		// If the job is active, reschedule it.
		if ( 'wpcron' === BackWPup_Option::get( $default_database_job_id, 'activetype', '' ) ) {
			$cron_next = self::cron_next( BackWPup_Option::get( $default_database_job_id, 'cron' ) );
			wp_schedule_single_event( $cron_next, 'backwpup_cron', [ 'arg' => $default_database_job_id ] );
		}

		return $cron_next ?? false;
	}

	/**
	 * Pre-authenticate the configured WordPress user before the init hook fires.
	 *
	 * External-link (runext) job starts are triggered by an outside cron service
	 * that hits wp-cron.php directly, without a BackWPup auth cookie.  When the
	 * "WordPress user" authentication method is active, mu-plugins that restrict
	 * wp-cron.php to a specific user would kill the request on init before
	 * BackWPup's cron_active() handler (registered on wp_loaded) can run.
	 *
	 * The runext nonce is validated before touching the current user, so this does
	 * not allow unauthenticated requests to escalate privileges.
	 */
	public static function preauth_for_external_run(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$run_type = isset( $_GET['backwpup_run'] ) ? sanitize_key( $_GET['backwpup_run'] ) : '';
		if ( 'runext' !== $run_type ) {
			return;
		}

		$authentication = get_site_option(
			'backwpup_cfg_authentication',
			[
				'method'  => '',
				'user_id' => 0,
			]
		);

		if ( empty( $authentication['user_id'] ) || 'user' !== $authentication['method'] ) {
			return;
		}

		$job_id         = isset( $_GET['jobid'] ) ? absint( $_GET['jobid'] ) : 0;
		$provided_nonce = isset( $_GET['_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_nonce'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$expected_nonce = md5( get_site_option( 'backwpup_cfg_jobrunauthkey' ) . $job_id );

		// Fallback for legacy external job links that used plain authkey (not MD5).
		// Mirrors cron_active() backward compatibility logic.
		if ( preg_match( '/^[a-f0-9]{32}$/i', $provided_nonce ) !== 1 ) {
			$expected_nonce = get_site_option( 'backwpup_cfg_jobrunauthkey' );
		}

		if ( ! hash_equals( $expected_nonce, $provided_nonce ) ) {
			return;
		}

		wp_set_current_user( (int) $authentication['user_id'] );
	}

	/**
	 * Filter WordPress's own cron_request to inject user authentication cookies.
	 *
	 * WordPress's spawn_cron() makes an unauthenticated loopback to wp-cron.php.
	 * When the "WordPress user" authentication method is configured, sites that
	 * restrict wp-cron.php access to a specific user (e.g. via a mu-plugin) will
	 * block that loopback, preventing scheduled BackWPup jobs from ever running.
	 *
	 * By injecting the configured user's auth cookie here, the loopback request
	 * arrives at wp-cron.php already authenticated, so the restriction passes and
	 * BackWPup's scheduled cron events fire normally.
	 *
	 * If the request already carries cookies (BackWPup's own get_jobrun_url() sets
	 * them before calling this filter), we return early to avoid duplicates.
	 *
	 * @param  array $cron_request The cron request data passed through the filter.
	 * @return array Filtered cron request data.
	 */
	public static function authenticate_cron_request( array $cron_request ): array {
		// BackWPup's own get_jobrun_url() requests, or cookies already set: don't add any.
		if ( ! empty( $cron_request['backwpup'] ) || ! empty( $cron_request['args']['cookies'] ) ) {
			return $cron_request;
		}

		$authentication = get_site_option(
			'backwpup_cfg_authentication',
			[
				'method'  => '',
				'user_id' => 0,
			]
		);

		if ( empty( $authentication['user_id'] ) || 'user' !== $authentication['method'] ) {
			return $cron_request;
		}

		foreach ( self::loopback_auth_cookies( (int) $authentication['user_id'] ) as $name => $value ) {
			$cron_request['args']['cookies'][] = new WP_Http_Cookie(
				[
					'name'  => $name,
					'value' => $value,
				]
			);
		}

		return $cron_request;
	}

	/**
	 * Mints the auth cookie a loopback request needs to arrive as the configured user.
	 *
	 * Never stored: it holds a raw session token, and stored rows end up in database backups.
	 *
	 * @param int $user_id The user configured for the "WordPress user" authentication.
	 *
	 * @return array<string, string> Cookie values by name, empty for an unknown user.
	 */
	public static function loopback_auth_cookies( int $user_id ): array {
		$user = get_userdata( $user_id );
		if ( empty( $user ) || ! $user->exists() ) {
			return [];
		}

		$expiration = time() + self::LOOPBACK_SESSION_LIFETIME;
		$token      = WP_Session_Tokens::get_instance( $user_id )->create( $expiration );

		return [ LOGGED_IN_COOKIE => wp_generate_auth_cookie( $user_id, $expiration, 'logged_in', $token ) ];
	}

	/**
	 * Deletes the auth cookies older versions cached in site transients, and ends their sessions.
	 *
	 * Ending the session is what makes the copies in backups already taken stop working.
	 *
	 * @return void
	 */
	public static function purge_cached_auth_cookies(): void {
		global $wpdb;

		[ $table, $name, $value ] = is_multisite()
			? [ $wpdb->sitemeta, 'meta_key', 'meta_value' ]
			: [ $wpdb->options, 'option_name', 'option_value' ];
		// Matches the value and timeout rows, on every network.
		$like = '%' . $wpdb->esc_like( 'transient' ) . '%' . $wpdb->esc_like( 'backwpup_cookies_' ) . '%';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$name} AS name, {$value} AS value FROM {$table} WHERE {$name} LIKE %s", $like ) );
		foreach ( (array) $rows as $row ) {
			self::end_cached_auth_session( (int) substr( (string) strrchr( $row->name, '_' ), 1 ), maybe_unserialize( $row->value ) );
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE {$name} LIKE %s", $like ) );
		// phpcs:enable

		// With a persistent object cache the transient is not in the table.
		$authentication = get_site_option( 'backwpup_cfg_authentication', [] );
		$user_id        = (int) ( $authentication['user_id'] ?? 0 );
		if ( $user_id ) {
			self::end_cached_auth_session( $user_id, get_site_transient( 'backwpup_cookies_' . $user_id ) );
			delete_site_transient( 'backwpup_cookies_' . $user_id );
		}
	}

	/**
	 * Destroys the session a cached auth cookie belongs to.
	 *
	 * @param int   $user_id The user the cookie was minted for.
	 * @param mixed $cookies The cached value, cookie values by name.
	 *
	 * @return void
	 */
	private static function end_cached_auth_session( int $user_id, $cookies ): void {
		if ( ! $user_id || ! is_array( $cookies ) || empty( $cookies[ LOGGED_IN_COOKIE ] ) ) {
			return;
		}

		$parts = wp_parse_auth_cookie( $cookies[ LOGGED_IN_COOKIE ], 'logged_in' );
		if ( ! empty( $parts['token'] ) ) {
			WP_Session_Tokens::get_instance( $user_id )->destroy( $parts['token'] );
		}
	}
}
