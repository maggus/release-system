<?php
/**
 * @package   AkeebaReleaseSystem
 * @copyright Copyright (c)2010-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU General Public License version 3, or later
 */

namespace Akeeba\Component\ARS\Administrator\Helper;

defined('_JEXEC') || die;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Pure helpers behind the `v1/ars/statistics` Web Services endpoint: date range validation, rolling
 * time windows and zero-filled daily series. No database, no Joomla factory; all times are UTC.
 *
 * @since  7.5.3
 */
abstract class DownloadStatistics
{
	/**
	 * Maximum number of days (inclusive) in a requested range.
	 *
	 * @since  7.5.3
	 */
	public const MAX_RANGE_DAYS = 731;

	/**
	 * Validates a requested date range, applying defaults of the last seven days.
	 *
	 * @param   string|null        $from  First day, `Y-m-d`. Null or empty for `$now - 6 days`.
	 * @param   string|null        $to    Last day, `Y-m-d`. Null or empty for `$now`.
	 * @param   DateTimeImmutable  $now   The current time (UTC).
	 *
	 * @return  array{0: string, 1: string}
	 * @throws  InvalidArgumentException  With a language key as the message.
	 * @since   7.5.3
	 */
	public static function range(?string $from, ?string $to, DateTimeImmutable $now): array
	{
		$now  = $now->setTimezone(new DateTimeZone('UTC'));
		$from = ($from === null || $from === '') ? $now->sub(new DateInterval('P6D'))->format('Y-m-d') : $from;
		$to   = ($to === null || $to === '') ? $now->format('Y-m-d') : $to;

		foreach ([$from, $to] as $day)
		{
			if (!self::isValidDay($day))
			{
				throw new InvalidArgumentException('COM_ARS_STATISTICS_ERR_BAD_DATE');
			}
		}

		if ($from > $to)
		{
			throw new InvalidArgumentException('COM_ARS_STATISTICS_ERR_BAD_RANGE');
		}

		$utc  = new DateTimeZone('UTC');
		$days = (new DateTimeImmutable($from, $utc))->diff(new DateTimeImmutable($to, $utc))->days + 1;

		if ($days > self::MAX_RANGE_DAYS)
		{
			throw new InvalidArgumentException('COM_ARS_STATISTICS_ERR_BAD_RANGE');
		}

		return [$from, $to];
	}

	/**
	 * Returns the two rolling windows, each as a half-open `[start, end)` pair.
	 *
	 * @param   DateTimeImmutable  $now  The current time (UTC).
	 *
	 * @return  array{last24Hours: array{0: DateTimeImmutable, 1: DateTimeImmutable}, sameTimeLastWeek: array{0: DateTimeImmutable, 1: DateTimeImmutable}}
	 * @since   7.5.3
	 */
	public static function windows(DateTimeImmutable $now): array
	{
		$now = $now->setTimezone(new DateTimeZone('UTC'));

		return [
			'last24Hours'      => [$now->sub(new DateInterval('PT24H')), $now],
			'sameTimeLastWeek' => [$now->sub(new DateInterval('P8D')), $now->sub(new DateInterval('P7D'))],
		];
	}

	/**
	 * Builds one entry per day from `$from` to `$to`, with zeros where there are no rows.
	 *
	 * @param   string  $from  First day, `Y-m-d`.
	 * @param   string  $to    Last day, `Y-m-d`.
	 * @param   array   $rows  Rows of `['day' => 'Y-m-d', 'authorized' => 0|1, 'total' => count]`.
	 *
	 * @return  list<array{date: string, downloads: int, refused: int}>
	 * @since   7.5.3
	 */
	public static function daily(string $from, string $to, array $rows): array
	{
		$counts = [];

		foreach ($rows as $row)
		{
			$key = ((int) $row['authorized']) === 1 ? 'downloads' : 'refused';

			$counts[$row['day']][$key] = ($counts[$row['day']][$key] ?? 0) + (int) $row['total'];
		}

		$utc    = new DateTimeZone('UTC');
		$day    = new DateTimeImmutable($from, $utc);
		$last   = new DateTimeImmutable($to, $utc);
		$result = [];

		while ($day <= $last)
		{
			$date     = $day->format('Y-m-d');
			$result[] = [
				'date'      => $date,
				'downloads' => $counts[$date]['downloads'] ?? 0,
				'refused'   => $counts[$date]['refused'] ?? 0,
			];
			$day      = $day->add(new DateInterval('P1D'));
		}

		return $result;
	}

	/**
	 * Is this a real calendar day written exactly as `YYYY-MM-DD`?
	 *
	 * @param   string  $day
	 *
	 * @return  bool
	 * @since   7.5.3
	 */
	private static function isValidDay(string $day): bool
	{
		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $day, $m))
		{
			return false;
		}

		return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
	}
}
