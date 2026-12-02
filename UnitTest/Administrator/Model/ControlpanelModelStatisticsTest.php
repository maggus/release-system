<?php
/**
 * @package   AkeebaReleaseSystem
 * @copyright Copyright (c)2010-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU General Public License version 3, or later
 */

namespace Akeeba\ARS\UnitTest\Administrator\Model;

defined('_JEXEC') or die;

use Akeeba\ARS\UnitTest\Stubs\RecordingDatabase;
use Akeeba\ARS\UnitTest\Stubs\RecordingQuery;
use Akeeba\Component\ARS\Administrator\Model\ControlpanelModel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Coverage for {@see ControlpanelModel::getApiStatistics()}, the model behind `GET v1/ars/statistics`.
 *
 * @since 7.5.3
 */
#[CoversClass(ControlpanelModel::class)]
#[Group('Model')]
class ControlpanelModelStatisticsTest extends TestCase
{
	/**
	 * A recording database which answers each loadAssocList() call from a queue, in order: the daily query first,
	 * then the rolling-windows query.
	 */
	private function database(array $daily, array $windows): RecordingDatabase
	{
		return new class($daily, $windows) extends RecordingDatabase
		{
			/** @var array[] */
			public array $queue;

			public function __construct(array $daily, array $windows)
			{
				$this->queue = [$daily, $windows];
			}

			public function loadAssocList($key = '', $column = null)
			{
				return array_shift($this->queue) ?? [];
			}
		};
	}

	private function model(RecordingDatabase $db): ControlpanelModel
	{
		$model = new ControlpanelModel([], null);
		$model->setDatabase($db);

		return $model;
	}

	private function now(): \DateTimeImmutable
	{
		return new \DateTimeImmutable('2026-12-02T10:15:00Z');
	}

	private function sql(RecordingQuery $query): string
	{
		return implode(' ', array_merge($query->selectCalls, $query->fromCalls, $query->whereCalls, $query->groupCalls));
	}

	public function testDailyQueryIsPortableAndHalfOpen(): void
	{
		$db = $this->database([], []);
		$this->model($db)->getApiStatistics($this->now(), '2026-11-26', '2026-12-02');

		/** @var RecordingQuery $query */
		$query = $db->queries[0];
		$sql   = $this->sql($query);

		$this->assertStringContainsString('CAST(', $sql);
		$this->assertStringContainsString('AS DATE)', $sql);
		$this->assertStringNotContainsString('DATE_FORMAT', $sql);
		$this->assertStringNotContainsString('DAYOFYEAR', $sql);
		$this->assertStringNotContainsString(' BETWEEN ', $sql);
		$this->assertStringContainsString('accessed_on` >= :from', $sql);
		$this->assertStringContainsString('accessed_on` < :toNext', $sql);

		$this->assertSame('2026-11-26 00:00:00', $query->bindValues[':from']);
		$this->assertSame('2026-12-03 00:00:00', $query->bindValues[':toNext']);
	}

	public function testWindowsQueryIsHalfOpenAndBoundByValue(): void
	{
		$db = $this->database([], []);
		$this->model($db)->getApiStatistics($this->now(), '2026-11-26', '2026-12-02');

		/** @var RecordingQuery $query */
		$query = $db->queries[1];
		$sql   = $this->sql($query);

		$this->assertStringNotContainsString(' BETWEEN ', $sql);

		// Each comparison, exactly: start inclusive (>=), end exclusive (<), against its own placeholder.
		foreach (
			[
				'dayStart'  => ['>=', '2026-12-01 10:15:00'],
				'dayEnd'    => ['<', '2026-12-02 10:15:00'],
				'weekStart' => ['>=', '2026-11-24 10:15:00'],
				'weekEnd'   => ['<', '2026-11-25 10:15:00'],
				'scanStart' => ['>=', '2026-11-24 10:15:00'],
				'scanEnd'   => ['<', '2026-12-02 10:15:00'],
			] as $name => [$operator, $value]
		)
		{
			$this->assertStringContainsString('`accessed_on` ' . $operator . ' :' . $name, $sql, $name);
			$this->assertStringNotContainsString('`accessed_on` <= :' . $name, $sql, $name);
			$this->assertStringNotContainsString('`accessed_on` > :' . $name, $sql, $name);
			$this->assertSame($value, $query->bindValues[':' . $name], $name);
		}

		$this->assertSame(
			[
				'2026-11-24 10:15:00', // Same time last week, from (now - 8 days)
				'2026-11-25 10:15:00', // Same time last week, to (now - 7 days)
				'2026-12-01 10:15:00', // Last 24 hours, from (now - 24 hours)
				'2026-12-02 10:15:00', // Last 24 hours, to; also the upper bound of the scan (now)
			],
			$this->sorted($query->bindValues)
		);
	}

	/**
	 * @param   array<string,string>  $values
	 *
	 * @return  string[]
	 */
	private function sorted(array $values): array
	{
		$values = array_values(array_unique($values));
		sort($values);

		return $values;
	}

	public function testShapeOfTheResult(): void
	{
		$db = $this->database(
			[
				['day' => '2026-11-30', 'authorized' => '1', 'total' => '5'],
				['day' => '2026-11-30', 'authorized' => '0', 'total' => '2'],
				['day' => '2026-12-02 00:00:00', 'authorized' => '1', 'total' => '7'],
			],
			[
				['authorized' => '1', 'last24' => '4', 'lastweek' => '3'],
				['authorized' => '0', 'last24' => '1', 'lastweek' => null],
			]
		);

		$result = $this->model($db)->getApiStatistics($this->now(), '2026-11-26', '2026-12-02');

		$this->assertSame(['generated', 'range', 'daily', 'recent'], array_keys($result));
		$this->assertSame('2026-12-02T10:15:00+00:00', $result['generated']);
		$this->assertSame(['from' => '2026-11-26', 'to' => '2026-12-02'], $result['range']);
		$this->assertCount(7, $result['daily']);
		$this->assertSame(['date' => '2026-11-30', 'downloads' => 5, 'refused' => 2], $result['daily'][4]);
		$this->assertSame(['date' => '2026-12-02', 'downloads' => 7, 'refused' => 0], $result['daily'][6]);
		$this->assertSame(['date' => '2026-12-01', 'downloads' => 0, 'refused' => 0], $result['daily'][5]);

		$this->assertSame(
			[
				'last24Hours'      => [
					'from'      => '2026-12-01T10:15:00+00:00',
					'to'        => '2026-12-02T10:15:00+00:00',
					'downloads' => 4,
					'refused'   => 1,
				],
				'sameTimeLastWeek' => [
					'from'      => '2026-11-24T10:15:00+00:00',
					'to'        => '2026-11-25T10:15:00+00:00',
					'downloads' => 3,
					'refused'   => 0,
				],
			],
			$result['recent']
		);
	}

	public function testAnEmptyLogGivesZeros(): void
	{
		$result = $this->model($this->database([], []))->getApiStatistics($this->now(), '2026-12-02', '2026-12-02');

		$this->assertSame([['date' => '2026-12-02', 'downloads' => 0, 'refused' => 0]], $result['daily']);
		$this->assertSame(0, $result['recent']['last24Hours']['downloads']);
		$this->assertSame(0, $result['recent']['sameTimeLastWeek']['refused']);
	}
}
