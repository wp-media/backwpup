<?php
declare(strict_types=1);

namespace WPMedia\BackWPup\Common;

/**
 * Allow-list for the sendmail command a user sets on the email destination.
 *
 * Swift Mailer 5 runs this command through a shell, so a character check is not
 * enough: only a known mail program with known options is accepted.
 */
final class SendmailCommand {

	/**
	 * Mail programs, by basename.
	 *
	 * @var string[]
	 */
	public const PROGRAMS = [
		'sendmail',
		'exim',
		'exim4',
		'msmtp',
		'ssmtp',
		'esmtp',
		'mini_sendmail',
		'nullmailer-inject',
	];

	/**
	 * Options that take no value. Swift Mailer needs -t or -bs.
	 *
	 * @var string[]
	 */
	public const FLAGS = [ '-t', '-i', '-oi', '-bs', '-odi', '-odb', '-odq' ];

	/**
	 * Tells whether a sendmail command is safe to hand to Swift Mailer.
	 *
	 * Also accepted: "-f <email>" (or "-f<email>"), and "-a <account>" for msmtp.
	 *
	 * @param string $command Sendmail command, program and options.
	 *
	 * @return bool
	 */
	public static function is_allowed( string $command ): bool {
		// Spaces only as separators: no tabs, newlines or shell characters reach the tokens. D: $ must not match before a final newline.
		if ( ! preg_match( '#^[A-Za-z0-9 ._@+/-]+$#D', $command ) ) {
			return false;
		}

		$tokens  = preg_split( '/ +/', trim( $command ) );
		$program = (string) array_shift( $tokens );

		if ( '/' !== substr( $program, 0, 1 ) || in_array( '..', explode( '/', $program ), true ) || ! in_array( self::program_name( $program ), self::PROGRAMS, true ) ) {
			return false;
		}

		if ( ! self::is_out_of_php_reach( $program ) ) {
			return false;
		}

		$has_mode = false;
		$count    = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];

			if ( in_array( $token, self::FLAGS, true ) ) {
				$has_mode = $has_mode || '-t' === $token || '-bs' === $token;
				continue;
			}

			if ( '-f' === $token || '-a' === $token ) {
				$value = $tokens[ ++$i ] ?? '';
			} elseif ( '-f' === substr( $token, 0, 2 ) ) {
				$value = substr( $token, 2 );
				$token = '-f';
			} else {
				return false;
			}

			// A local envelope sender such as www-data@web01 has no dotted domain.
			if ( '-f' === $token && ! preg_match( '/^[A-Za-z0-9._+][A-Za-z0-9._+-]*@[A-Za-z0-9.-]+$/', $value ) ) {
				return false;
			}

			if ( '-a' === $token && ( 'msmtp' !== basename( $program ) || ! preg_match( '/^[A-Za-z0-9_][A-Za-z0-9._-]*$/', $value ) ) ) {
				return false;
			}
		}

		return $has_mode;
	}

	/**
	 * Program basename, with the MTA suffix of RHEL alternatives dropped (sendmail.postfix is sendmail).
	 *
	 * @param string $program Absolute path of the mail program.
	 *
	 * @return string
	 */
	private static function program_name( string $program ): string {
		return (string) preg_replace( '/^sendmail\.[a-z0-9]+$/', 'sendmail', basename( $program ) );
	}

	/**
	 * Tells whether PHP could not have planted the program: neither it nor any folder up to the root is owned or writable by PHP.
	 *
	 * Ancestors count too, as owning one lets PHP rename the folders below it and put its own program in place.
	 * Any other owner is fine (root, bin, nobody on NFS). As root or without posix, the user who could plant it is unknown: only root is trusted.
	 *
	 * @param string $program Absolute path of the mail program.
	 *
	 * @return bool
	 */
	private static function is_out_of_php_reach( string $program ): bool {
		$euid = function_exists( 'posix_geteuid' ) ? posix_geteuid() : null;
		$euid = 0 === $euid ? null : $euid;

		$path = $program;

		do {
			// Unknown owner (missing file, open_basedir) is left to the exec, silenced as open_basedir warns.
			$owner = @fileowner( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( false !== $owner && ( null === $euid ? 0 !== $owner : ( $euid === $owner || is_writable( $path ) ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- No WP_Filesystem for a system path.
				return false;
			}

			$parent = $path;
			$path   = dirname( $path );
		} while ( $path !== $parent );

		return true;
	}
}
