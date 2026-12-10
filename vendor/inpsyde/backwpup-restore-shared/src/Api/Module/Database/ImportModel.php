<?php

declare(strict_types=1);

/**
 * Import Model.
 *
 * @since   1.0.0
 */

namespace Inpsyde\Restore\Api\Module\Database;

use Exception;
use Inpsyde\Restore\AjaxHandler;
use Inpsyde\Restore\Api\Module\Database\Exception\DatabaseQueryException;
use Inpsyde\Restore\Api\Module\Database\Exception\SqlException;
use Inpsyde\Restore\Api\Module\ImportInterface;
use Inpsyde\Restore\Api\Module\Registry;
use Inpsyde\Restore\Infrastructure\EventSourceTrait;
use Psr\Log\LoggerInterface;

/**
 * Imports an SQL file into the database.
 *
 * @psalm-import-type DbPos from ImportFileInterface
 */
final class ImportModel implements ImportInterface
{
    use EventSourceTrait;

    /**
     * @var DatabaseTypeFactory
     */
    private $db_connection;

    /**
     * @var ImportFileFactory
     */
    private $file_import;

    /**
     * @var Registry
     */
    private $registry;

    /**
     * @var LoggerInterface
     */
    private $logger;

    /**
     * Context.
     *
     * The context in which the instance operates. Default is `event_source`, which means
     * the instance is used in a EventSource request.
     *
     * @var string
     */
    private $context = AjaxHandler::EVENT_SOURCE_CONTEXT;

    /**
     * Number of replacements made in database.
     *
     * @var int
     */
    private $replacements;

    public function __construct(
        DatabaseTypeFactory $db_connection,
        ImportFileFactory $file_import,
        Registry $registry,
        LoggerInterface $logger
    ) {
        $this->db_connection = $db_connection;
        $this->file_import = $file_import;
        $this->registry = $registry;
        $this->logger = $logger;
        $this->replacements = 0;
    }

    public function import(): void // phpcs:ignore
    {
        $errors = 0;
        $database = $this->db_connection->database_type();
        if (!$database instanceof DatabaseInterface) {
            throw new \InvalidArgumentException(__('Could not find a valid database', 'backwpup'));
        }

        $database->connect();

        // Set sql_mode to prevent strict error on zero date
        $database->query("SET sql_mode = ''");
        // Prevent issues when dropping a table that has a foreign key.
        $database->query('SET FOREIGN_KEY_CHECKS = 0');

        $file = $this->file_import->import_file('sql');
        if (!$file instanceof ImportFileInterface) {
            throw new \InvalidArgumentException(
                __('Could not find database file importer', 'backwpup')
            );
        }

        $file->set_import_file($this->registry->dbdumpfile);

        // Save file size to calculate percentage of file process for output
        $this->registry->dbdumpsize = $file->get_file_size();

        if ($this->registry->dbdumppos !== null) {
            $file->set_position($this->registry->dbdumppos);
        }

        $query = $file->get_query();

        $response = null;

        // Leave some room for the protocol overhead.
        $max_packet = method_exists($database, 'max_allowed_packet') ? $database->max_allowed_packet() : 0;
        $max_query_length = $max_packet > 0 ? $max_packet - 1024 : 0;

        while (!empty($query)) {
            try {
                $query = $this->replace($query, $database);
                $response = 0;
                foreach ($this->split_query($query, $max_query_length) as $part) {
                    $response += $database->query($part);
                }
            } catch (Exception $exc) {
                $this->logger->error($exc->getMessage());
                ++$errors;

                // Without a connection every following query fails too. Stop with a clear message.
                if (method_exists($database, 'connection_lost') && $database->connection_lost()) {
                    preg_match('/`(\w+)`/i', $query, $match);
                    throw new DatabaseQueryException(
                        sprintf(
                            __(
                                'The database server closed the connection while restoring table %1$s (query size %2$s, server limit max_allowed_packet %3$s). Increase max_allowed_packet on the database server and restore again.',
                                'backwpup'
                            ),
                            $match[1] ?? '?',
                            self::format_bytes(\strlen($query)),
                            $max_packet > 0 ? self::format_bytes($max_packet) : '?'
                        )
                    );
                }
            }

            // Only for event source calls and only when rows are stored into the db.
            if ($response && $this->context === AjaxHandler::EVENT_SOURCE_CONTEXT) {
                preg_match('/`(\w+)`/i', $query, $match);
                $this->echoEventData(
                    'message',
                    [
                        'message' => $match[1] ?? '',
                        'state' => 'progress',
                    ]
                );
            }

            // Update the restoring progress.
            $this->registry->dbdumppos = $file->get_position();
            $this->save_progress();

            $query = $file->get_query();
        }

        $database->query('SET FOREIGN_KEY_CHECKS = 1');

        // After we have finished to import, let's update one last time the progress.
        // We cannot get the 100% in the log because may be the latest query return a value
        // valuable as false,
        // and the progress is not saved the last time.
        $this->registry->dbdumppos = $file->get_position();
        $this->registry->finish_job('db_restore');
        $this->save_progress();

        // Clean.
        unset(
            $file,
            $database,
            $query
        );

        // Report replacements made
        if ($this->replacements > 0) {
            $this->logger->info(
                sprintf(
                    __('Replacements made: %1$d', 'backwpup'),
                    $this->replacements
                )
            );

            // Reset replacements in case there are more queries
            $this->replacements = 0;
        }

        if ($this->context === AjaxHandler::EVENT_SOURCE_CONTEXT) {
            $message = $errors !== 0
                ? __('Database restored with errors.', 'backwpup')
                : __('Database restored successfully.', 'backwpup');

            $this->echoEventData(
                'message',
                [
                    'message' => $message,
                    'state' => 'done',
                ]
            );
        }
    }

    /**
     * Perform replacements in query.
     *
     * @param string            $query    The database query to search and replace
     * @param DatabaseInterface $database The database connection
     *
     * @return string The replaced query
     */
    /**
     * Splits a multi-row INSERT that is larger than the server accepts into several INSERTs.
     *
     * BackWPup and mysqldump write one row per line ("(...),\n"); line breaks inside values are
     * escaped, so a ")," followed by a line break and "(" always separates two rows.
     *
     * @return string[]
     */
    private function split_query(string $query, int $max_length): array
    {
        if ($max_length <= 0 || \strlen($query) <= $max_length) {
            return [$query];
        }

        if (preg_match('/^(INSERT\s+INTO\s+.+?\s+VALUES\s*)\(/is', $query, $matches) !== 1) {
            return [$query];
        }

        $header = rtrim($matches[1]) . "\n";
        $body = rtrim(substr($query, \strlen($matches[1])));
        if (substr($body, -1) === ';') {
            $body = substr($body, 0, -1);
        }

        $rows = preg_split('/\),\r?\n(?=\()/', $body);
        if (!\is_array($rows) || \count($rows) < 2) {
            return [$query];
        }

        $last = \count($rows) - 1;
        foreach ($rows as $index => $row) {
            if ($index !== $last) {
                $rows[$index] = $row . ')';
            }
        }

        $parts = [];
        $current = [];
        $current_length = \strlen($header);
        foreach ($rows as $row) {
            $row_length = \strlen($row) + 2;
            if ($current && $current_length + $row_length > $max_length) {
                $parts[] = $header . implode(",\n", $current) . ';';
                $current = [];
                $current_length = \strlen($header);
            }
            $current[] = $row;
            $current_length += $row_length;
        }
        if ($current) {
            $parts[] = $header . implode(",\n", $current) . ';';
        }

        if (\count($parts) > 1) {
            $this->logger->info(
                sprintf(
                    'Split a %1$s query into %2$d queries to stay below max_allowed_packet.',
                    self::format_bytes(\strlen($query)),
                    \count($parts)
                )
            );
        }

        return $parts;
    }

    private static function format_bytes(int $bytes): string
    {
        return \function_exists('size_format') ? (string) size_format($bytes, 1) : $bytes . ' B';
    }

    private function replace(string $query, DatabaseInterface $database): string
    {
        if (!$this->registry->old_url || !$this->registry->new_url) {
            return $query;
        }

        // Only operate on INSERT queries
        if (strtoupper(substr($query, 0, 6)) !== 'INSERT') {
            return $query;
        }

        // Cache the old query in case there is an error
        $old_query = $query;

        // Attempt to parse the query
        try {
            $matched = preg_match(
                '/^INSERT\s+INTO\s+.*\((?<fields>[^)]+)\)\s+VALUES\s*(?<values>.+)/is',
                $query,
                $matches,
                PREG_OFFSET_CAPTURE
            );

            if ($matched !== 1) {
                throw new SqlException();
            }

            $fields = preg_split('/,\s*/', $matches['fields'][0]);
            if ($fields === false) {
                throw new SqlException();
            }

            $fields = array_map(static function (string $field): string {
                // Allow hierarchical fields
                $parts = explode('.', $field);

                return strtolower(trim(array_pop($parts), '`'));
            }, $fields);

            $position = $matches['values'][1];

            // Tokenize and process until query is parsed
            while ($position < \strlen($query)) {
                $query = $this->processNextToken($query, $position, $fields, $database);
            }
        } catch (SqlException $e) {
            $this->logger->warning(
                sprintf(
                    __(
                        'Malformed query encountered; cannot perform replace. Query: %s',
                        'backwpup'
                    ),
                    $old_query
                )
            );

            // Always return original
            return $old_query;
        }

        return $query;
    }

    /**
     * Process next token in query.
     *
     * @param string            $query    The entire query being parsed
     * @param int               $position The current position of parsing
     * @param array<string>     $fields   The array of fields for this query
     * @param DatabaseInterface $database The database connection
     *
     * @throws SqlException If query is malformed
     *
     * @return string The query parsed at the next token
     */
    private function processNextToken(
        string $query,
        int &$position,
        array &$fields,
        DatabaseInterface $database
    ): string {
        if (key($fields) === 0 && $query[$position] === '(') {
            ++$position;
        }

        $query = $this->processField($query, $position, $fields, $database);

        // If next character is a comma, then we are moving to the next field
        if ($query[$position] === ',') {
            preg_match(
                '/,\s*(?<remaining>.+)/sA',
                $query,
                $matches,
                PREG_OFFSET_CAPTURE,
                $position
            );
            $position = $matches['remaining'][1];
            next($fields);
        } elseif ($query[$position] === ')') {
            // End of record
            ++$position;

            // If comma, we have another record
            if ($query[$position] === ',') {
                preg_match(
                    '/,\s*(?<remaining>.+)/sA',
                    $query,
                    $matches,
                    PREG_OFFSET_CAPTURE,
                    (int) $position
                );
                $position = $matches['remaining'][1];
                reset($fields);
            } elseif ($query[$position] === ';') {
                ++$position;
            }
        }

        return $query;
    }

    /**
     * Process the next field.
     *
     * @param string            $query    The entire query being parsed
     * @param int               $position The current position of parsing
     * @param array<string>     $fields   The array of fields for this query
     * @param DatabaseInterface $database The database connection
     *
     * @throws SqlException If query is malformed
     *
     * @return string The query parsed at the next field
     */
    private function processField(
        string $query,
        int &$position,
        array $fields,
        DatabaseInterface $database
    ): string {
        $matchNonString = preg_match(
            '/[^\'",)]+(?=,\s*|\))(?<remaining>.+)/sA',
            $query,
            $matches,
            PREG_OFFSET_CAPTURE,
            $position
        );
        $matchShortString = !$matchNonString && preg_match(
            '/(?<value>([\'"]).?\2)(?=,\s*|\))(?<remaining>.+)/sA',
            $query,
            $matches,
            PREG_OFFSET_CAPTURE,
            $position
        );
        /** @var array<string, string> $matchesLong */
        $matchesLong = [];
        // TODO: this boundary check only inspects one preceding byte for an escaped quote, so a
        // value ending in an escaped backslash isn't recognised as the literal's real end.
        // Tracked as a follow-up, separate from the fix above.
        $matchLongString = !$matchNonString && !$matchShortString && preg_match(
            '/(?<value>([\'"]).+?[^\\\]\2)(?=,\s*|\))(?<remaining>.+)/sA',
            $query,
            $matchesLong,
            0,
            $position
        );

        if ($matchNonString) {
            // Non-string parameter, which we don't care about
            $position = $matches['remaining'][1];
        } elseif ($matchShortString) {
            // One or zero characters in string value
            $position = $matches['remaining'][1];
        } elseif ($matchLongString) {
            $value = $matchesLong['value'];

            if (current($fields) === 'guid') {
                // Skip any guid field
                $position += \strlen($value);
            } else {
                $new_value = $this->replaceValue(
                    $value,
                    $database
                );

                $query = substr_replace(
                    $query,
                    $new_value,
                    $position,
                    \strlen($value)
                );

                $position += \strlen($new_value);
            }
        } else {
            // Does not match, so error
            throw new SqlException();
        }

        return $query;
    }

    /**
     * Perform replacement for migration on a specific value.
     *
     * @param string            $value    The value to search and replace
     * @param DatabaseInterface $database The database connection
     *
     * @return string The replaced value
     */
    private function replaceValue(string $value, DatabaseInterface $database): string
    {
        static $esc_old_url, $esc_new_url;
        if (!isset($esc_old_url)) {
            $esc_old_url = $database->escape($this->registry->old_url);
        }
        if (!isset($esc_new_url)) {
            $esc_new_url = $database->escape($this->registry->new_url);
        }

        $escQuote = '\\"';

        // Pure optimisation: with no `s:` anywhere, the walker below would produce exactly one
        // flushed span covering the whole value, so skip straight to that.
        if (strpos($value, 's:') === false) {
            $value = str_replace($esc_old_url, $esc_new_url, $value, $count);
            $this->replacements += $count;

            return $value;
        }

        // Rewrite old->new URL everywhere, but never grow/shrink a serialized string's body
        // without recomputing its declared `s:<length>:"...";` length to match. Every byte span
        // that is NOT the body of a segment we actually validated (including look-alikes that
        // fail validation) is a "plain span" and always gets str_replace'd when flushed, so no
        // legitimate URL occurrence can ever be silently skipped.
        $result = '';
        $plainStart = 0;
        $searchFrom = 0;

        $candidate = strpos($value, 's:', $searchFrom);
        while ($candidate !== false) {
            $segment = $this->matchSerializedString($value, $candidate, $escQuote);

            if ($segment === null) {
                // Not a genuine serialized-string segment here; its bytes stay in the pending
                // plain span and will be str_replace'd together with it once flushed.
                $searchFrom = $candidate + 1;
                $candidate = strpos($value, 's:', $searchFrom);

                continue;
            }

            [$body, $declaredLength, $consumedLength] = $segment;

            $plainText = substr($value, $plainStart, $candidate - $plainStart);
            $result .= str_replace($esc_old_url, $esc_new_url, $plainText, $count);
            $this->replacements += $count;

            // The body may itself be (or contain) genuine serialized PHP data, e.g. a
            // serialized array stored inside a string column, so recurse instead of a flat
            // str_replace: that keeps any nested declared length in sync too.
            $newBody = $this->replaceValue($body, $database);
            $newDeclaredLength = $declaredLength
                + $this->rawByteLength($newBody, $escQuote)
                - $this->rawByteLength($body, $escQuote);
            $result .= "s:{$newDeclaredLength}:{$escQuote}{$newBody}{$escQuote};";

            $searchFrom = $plainStart = $candidate + $consumedLength;
            $candidate = strpos($value, 's:', $searchFrom);
        }

        $plainText = substr($value, $plainStart);
        $result .= str_replace($esc_old_url, $esc_new_url, $plainText, $count);
        $this->replacements += $count;

        return $result;
    }

    /**
     * Try to parse a serialized string `s:<length>:"<raw bytes>";` at an exact position,
     * honoring the declared length rather than searching for a closing quote.
     *
     * @return array{0: string, 1: int, 2: int}|null [body, declaredLength, consumedLength]
     */
    private function matchSerializedString(string $value, int $position, string $escQuote): ?array
    {
        if (
            preg_match(
                '/s:(?<length>\d+):' . preg_quote($escQuote, '/') . '/A',
                $value,
                $matches,
                0,
                $position
            ) !== 1
        ) {
            return null;
        }

        $declaredLength = (int) $matches['length'];
        $bodyStart = $position + \strlen($matches[0]);
        $valueLength = \strlen($value);

        // The declared length can never need more raw bytes than remain in the buffer, since
        // each raw byte consumes at least one buffer byte. Rejecting here bounds the walk below
        // and rules out a crafted huge/overflowing length (e.g. `s:999999999999:"`).
        if ($declaredLength > $valueLength - $bodyStart) {
            return null;
        }

        $cursor = $bodyStart;
        $remaining = $declaredLength;
        while ($remaining > 0) {
            if ($cursor >= $valueLength) {
                return null;
            }
            // A literal backslash always introduces a 2-byte SQL-escaped unit (MySQL escapes
            // `\`, `"`, `'`, `\n`, `\r`, `\0` and Ctrl-Z each as backslash + one byte); any other
            // byte is exactly 1 raw byte.
            $cursor += $value[$cursor] === $escQuote[0] ? 2 : 1;
            --$remaining;
        }

        if (substr($value, $cursor, \strlen($escQuote) + 1) !== $escQuote . ';') {
            return null;
        }

        // Require the same serialization-boundary context the old regex did (preceded by one of
        // '";{} and followed by one of '"} or a type marker like i:/a:/O:/N;), so a coincidental
        // byte-accurate `s:<n>:"...";` inside ordinary plain-text content isn't mistaken for a
        // real serialized string and "repaired". '}' is a valid predecessor too: it appears
        // whenever the previous array/object value closes right before the next key or value.
        if (
            $position === 0
            || !\in_array($value[$position - 1], ["'", '"', ';', '{', '}'], true)
        ) {
            return null;
        }

        $afterTerminator = $cursor + \strlen($escQuote) + 1;
        if (
            preg_match('/[\'"}]|[sidbaOCER]:|N;/A', $value, $matches, 0, $afterTerminator) !== 1
        ) {
            return null;
        }

        $body = substr($value, $bodyStart, $cursor - $bodyStart);
        $consumedLength = $afterTerminator - $position;

        return [$body, $declaredLength, $consumedLength];
    }

    /**
     * Count the raw (unescaped) PHP string bytes represented by an SQL-escaped buffer,
     * using the same convention as the cursor walk above: a literal backslash plus the
     * following byte is one escaped unit and counts as a single raw byte.
     */
    private function rawByteLength(string $buffer, string $escQuote): int
    {
        $length = 0;
        $cursor = 0;
        $bufferLength = \strlen($buffer);
        while ($cursor < $bufferLength) {
            $cursor += $buffer[$cursor] === $escQuote[0] ? 2 : 1;
            ++$length;
        }

        return $length;
    }

    /**
     * Save Restore Progress.
     *
     * Helper method for calculating the progress of DB file restore and saving it to registry.
     */
    private function save_progress(): void
    {
        $progress = (int) floor(
            ($this->registry->dbdumppos['pos'] / $this->registry->dbdumpsize) * 100
        );

        // Log valid progress and not log the same value multiple times.
        if ($progress > 0 && $progress > $this->registry->migration_progress) {
            $this->registry->update_progress($progress);
            $this->logger->info(
                sprintf(
                    'SQL File restore: dbdumpos [%d], dbdumpsize [%d], progress [%d]',
                    $this->registry->dbdumppos['pos'],
                    $this->registry->dbdumpsize,
                    $progress
                )
            );
        }
    }
}
