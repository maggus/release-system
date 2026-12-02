<?php
/**
 * @package   AkeebaReleaseSystem
 * @copyright Copyright (c)2010-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU General Public License version 3, or later
 */

namespace Akeeba\ARS\UnitTest\Administrator\Helper;

defined('_JEXEC') or die;

use Akeeba\Component\ARS\Administrator\Helper\DownloadStatistics;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Pure date-range, rolling-window and zero-filling logic behind the `v1/ars/statistics` endpoint.
 */
#[CoversClass(DownloadStatistics::class)]
#[Group('Helper')]
class DownloadStatisticsTest extends TestCase
{
	private function utc(string $time): DateTimeImmutable
	{
		return new DateTimeImmutable($time, new DateTimeZone('UTC'));
	}

	public function testRangeDefaultsToTheLastSevenDays(): void
	{
		$now = $this->utc('2026-12-02T10:15:00Z');

		$this->assertSame(['2026-11-26', '2026-12-02'], DownloadStatistics::range(null, null, $now));
		$this->assertSame(['2026-11-26', '2026-12-02'], DownloadStatistics::range('', '', $now));
	}

	public function testRangeAcceptsExplicitDays(): void
	{
		$now = $this->utc('2026-12-02T10:15:00Z');

		$this->assertSame(['2024-02-28', '2024-03-01'], DownloadStatistics::range('2024-02-28', '2024-03-01', $now));
	}

	public static function badDateProvider(): array
	{
		return [
			'impossible day'    => ['2026-02-30'],
			'unpadded'          => ['2026-1-01'],
			'trailing newline'  => ["2026-12-01\n"],
			'word'              => ['yesterday'],
			'with time'         => ['2026-12-01T00:00'],
		];
	}

	#[DataProvider('badDateProvider')]
	public function testRangeRefusesBadDates(string $bad): void
	{
		$now = $this->utc('2026-12-02T10:15:00Z');

		foreach ([[$bad, '2026-12-02'], ['2026-11-01', $bad]] as [$from, $to])
		{
			try
			{
				DownloadStatistics::range($from, $to, $now);
				$this->fail('Expected an InvalidArgumentException');
			}
			catch (InvalidArgumentException $e)
			{
				$this->assertSame('COM_ARS_STATISTICS_ERR_BAD_DATE', $e->getMessage());
			}
		}
	}

	public function testRangeRefusesBadRanges(): void
	{
		$now = $this->utc('2026-12-02T10:15:00Z');

		foreach ([['2026-12-02', '2026-12-01'], ['2024-01-01', '2026-01-01']] as [$from, $to])
		{
			try
			{
				DownloadStatistics::range($from, $to, $now);
				$this->fail('Expected an InvalidArgumentException');
			}
			catch (InvalidArgumentException $e)
			{
				$this->assertSame('COM_ARS_STATISTICS_ERR_BAD_RANGE', $e->getMessage());
			}
		}

		$this->assertSame(
			['2024-01-01', '2025-12-31'], DownloadStatistics::range('2024-01-01', '2025-12-31', $now)
		);
	}

	public function testWindows(): void
	{
		$w = DownloadStatistics::windows($this->utc('2026-12-02T10:15:00Z'));

		$this->assertSame('2026-12-01T10:15:00Z', $w['last24Hours'][0]->format('Y-m-d\TH:i:s\Z'));
		$this->assertSame('2026-12-02T10:15:00Z', $w['last24Hours'][1]->format('Y-m-d\TH:i:s\Z'));
		$this->assertSame('2026-11-24T10:15:00Z', $w['sameTimeLastWeek'][0]->format('Y-m-d\TH:i:s\Z'));
		$this->assertSame('2026-11-25T10:15:00Z', $w['sameTimeLastWeek'][1]->format('Y-m-d\TH:i:s\Z'));

		$w = DownloadStatistics::windows($this->utc('2026-03-30T01:00:00Z'));

		$this->assertSame('2026-03-22T01:00:00Z', $w['sameTimeLastWeek'][0]->format('Y-m-d\TH:i:s\Z'));
	}

	public function testDailyFillsMissingDaysAndSplitsRefused(): void
	{
		$rows = [
			['day' => '2026-11-30', 'authorized' => '1', 'total' => '5'],
			['day' => '2026-11-30', 'authorized' => '0', 'total' => '2'],
			['day' => '2026-12-02', 'authorized' => 1, 'total' => 7],
			['day' => '2026-11-29', 'authorized' => 1, 'total' => 99],
		];

		$this->assertSame(
			[
				['date' => '2026-11-30', 'downloads' => 5, 'refused' => 2],
				['date' => '2026-12-01', 'downloads' => 0, 'refused' => 0],
				['date' => '2026-12-02', 'downloads' => 7, 'refused' => 0],
			],
			DownloadStatistics::daily('2026-11-30', '2026-12-02', $rows)
		);
	}

	public function testDailyCrossesAMonthAndALeapDay(): void
	{
		$this->assertSame(
			[
				['date' => '2024-02-28', 'downloads' => 0, 'refused' => 0],
				['date' => '2024-02-29', 'downloads' => 0, 'refused' => 0],
				['date' => '2024-03-01', 'downloads' => 0, 'refused' => 0],
			],
			DownloadStatistics::daily('2024-02-28', '2024-03-01', [])
		);
	}
}
