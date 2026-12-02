<?php
/**
 * @package   AkeebaReleaseSystem
 * @copyright Copyright (c)2010-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU General Public License version 3, or later
 */

namespace Akeeba\ARS\IntegrationTest\Tests;

defined('_JEXEC') or die;

use Akeeba\ARS\IntegrationTest\AbstractE2ETestCase;
use Akeeba\ARS\IntegrationTest\Engine\Response;
use Akeeba\ARS\IntegrationTest\Engine\Surfer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * `GET v1/ars/statistics`: daily served/refused download counts and the rolling 24-hour windows.
 *
 * Tests which assert daily counts query a range of past days (March 2020) no other test's log rows touch.
 * Every row this class inserts carries a referer marker and is removed in tearDown().
 *
 * @since 7.5.3
 */
#[Group('api')]
#[Group('statistics')]
class ApiStatisticsTest extends AbstractE2ETestCase
{
	private const REFERER = 'e2e-stats';

	private const IP = '203.0.113.77';

	protected function tearDown(): void
	{
		$this->db()->query('DELETE FROM `#__ars_log` WHERE referer = ?', [self::REFERER]);

		parent::tearDown();
	}

	public function testDailyCountsServedAndRefusedPerUtcDay(): void
	{
		$this->logRow('2020-03-01 23:59:59', 1);
		$this->logRow('2020-03-02 00:00:00', 1);
		$this->logRow('2020-03-02 00:00:00', 1);
		$this->logRow('2020-03-02 12:00:00', 0);

		$response = $this->api('GET', 'v1/ars/statistics?from=2020-03-01&to=2020-03-03');

		$this->assertStatus(200, $response);

		$attributes = $response->json()['data']['attributes'];

		$this->assertSame(['from' => '2020-03-01', 'to' => '2020-03-03'], $attributes['range']);
		$this->assertSame(
			[
				['date' => '2020-03-01', 'downloads' => 1, 'refused' => 0],
				['date' => '2020-03-02', 'downloads' => 2, 'refused' => 1],
				['date' => '2020-03-03', 'downloads' => 0, 'refused' => 0],
			],
			$attributes['daily']
		);
	}

	public function testRecentWindowsCountTheLastDayAndTheSameDayLastWeek(): void
	{
		$beforeResponse = $this->api('GET', 'v1/ars/statistics');

		$this->assertStatus(200, $beforeResponse);

		$before = $beforeResponse->json()['data']['attributes']['recent'];

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$this->logRow($now->modify('-1 hour')->format('Y-m-d H:i:s'), 1);
		$this->logRow($now->modify('-25 hours')->format('Y-m-d H:i:s'), 1);
		$this->logRow($now->modify('-7 days -1 hour')->format('Y-m-d H:i:s'), 1);
		$this->logRow($now->modify('-2 hours')->format('Y-m-d H:i:s'), 0);

		$afterResponse = $this->api('GET', 'v1/ars/statistics');

		$this->assertStatus(200, $afterResponse);

		$after = $afterResponse->json()['data']['attributes']['recent'];

		$this->assertSame($before['last24Hours']['downloads'] + 1, $after['last24Hours']['downloads']);
		$this->assertSame($before['last24Hours']['refused'] + 1, $after['last24Hours']['refused']);
		$this->assertSame($before['sameTimeLastWeek']['downloads'] + 1, $after['sameTimeLastWeek']['downloads']);
		$this->assertSame($before['sameTimeLastWeek']['refused'], $after['sameTimeLastWeek']['refused']);
		$this->assertMatchesRegularExpression(
			'/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/',
			$after['last24Hours']['from']
		);
	}

	public function testDefaultRangeIsTheLastSevenDaysEndingToday(): void
	{
		$before   = gmdate('Y-m-d');
		$response = $this->api('GET', 'v1/ars/statistics');
		$after    = gmdate('Y-m-d');

		$this->assertStatus(200, $response);

		$data = $response->json()['data'];

		$this->assertSame('statistics', $data['type']);
		$this->assertSame('current', $data['id']);
		$this->assertCount(7, $data['attributes']['daily']);
		// Either date is right: the request may straddle UTC midnight.
		$this->assertContains($data['attributes']['daily'][6]['date'], [$before, $after]);
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function badParameterProvider(): array
	{
		return [
			'impossible date'  => ['from=2020-02-30'],
			'from after to'    => ['from=2020-03-03&to=2020-03-01'],
			'range too long'   => ['from=2018-01-01&to=2020-01-03'],
			'array parameter'  => ['from[]=x'],
		];
	}

	#[DataProvider('badParameterProvider')]
	public function testBadParametersAre400(string $query): void
	{
		$response = $this->api('GET', 'v1/ars/statistics?' . $query);

		$this->assertStatus(400, $response);
		// The error is translated: the controller loads com_ars's admin language first.
		$this->assertStringNotContainsString('COM_ARS_STATISTICS_ERR_', $response->body);
	}

	public function testNoLogFieldsInTheAnswer(): void
	{
		$this->logRow('2020-03-02 00:00:00', 1);

		$response = $this->api('GET', 'v1/ars/statistics?from=2020-03-01&to=2020-03-03');

		$this->assertStatus(200, $response);
		$this->assertStringNotContainsString(self::IP, $response->body);
		$this->assertStringNotContainsString(self::REFERER, $response->body);
	}

	public function testCategoriesStillRoute(): void
	{
		$categoryId = static::$fixtures->categoryId('restricted');

		foreach (['v1/ars', 'v1/ars/categories', 'v1/ars/categories/' . $categoryId, 'v1/ars/' . $categoryId] as $path)
		{
			$this->assertStatus(200, $this->api('GET', $path), $path);
		}
	}

	private function logRow(string $accessedOn, int $authorized): void
	{
		$this->db()->insert(
			'#__ars_log',
			[
				'user_id'     => 0,
				'item_id'     => 0,
				'accessed_on' => $accessedOn,
				'referer'     => self::REFERER,
				'ip'          => self::IP,
				'authorized'  => $authorized,
			]
		);
	}

	/**
	 * A raw JSON:API GET with the manager's token.
	 */
	private function api(string $verb, string $path): Response
	{
		$surfer = new Surfer(static::$config->getSiteUrl());

		return $surfer->request(
			$verb,
			$this->apiUrl($path),
			null,
			[
				'Accept'         => 'application/vnd.api+json',
				'X-Joomla-Token' => static::$fixtures->apiToken('manager'),
			]
		);
	}
}
