<?php
/**
 * @package   AkeebaReleaseSystem
 * @copyright Copyright (c)2010-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU General Public License version 3, or later
 */

namespace Akeeba\Component\ARS\Administrator\Model;

defined('_JEXEC') or die;

use Akeeba\Component\ARS\Administrator\Helper\ComponentParams;
use Akeeba\Component\ARS\Administrator\Helper\DbQuery;
use Akeeba\Component\ARS\Administrator\Helper\DownloadStatistics;
use DateInterval;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\ParameterType;

#[\AllowDynamicProperties]
class ControlpanelModel extends BaseDatabaseModel
{
	/**
	 * Checks if there is at least one menu entry that shows all the categories.
	 * This is needed because otherwise JRoute won't find any suitable menu
	 *
	 * @return bool
	 */
	public function needsCategoriesMenu(): bool
	{
		$db = $this->getDatabase();

		$query = DbQuery::create($db)
			->select('COUNT(id)')
			->from('#__menu')
			->where($db->qn('link') . ' = ' . $db->q('index.php?option=com_ars&view=categories&layout=repository'))
			->where($db->qn('published') . ' = ' . $db->q(1));

		return ($db->setQuery($query)->loadResult() ?: 0) >= 1;
	}

	/**
	 * Save some magic variables we need
	 *
	 * @return  void
	 */
	public function saveMagicVariables(): void
	{
		$params = ComponentHelper::getParams($this->option);
		$dirty  = false;

		// Store the URL to this site?
		$siteUrl = Uri::root(false);

		if ($siteUrl !== $params->get('siteurl'))
		{
			$params->set('siteurl', $siteUrl);
			$dirty = true;
		}

		// If any change was made save the component parameters back to the database
		if ($dirty)
		{
			ComponentParams::save($params);
		}
	}

	/**
	 * Returns the total number of (authorized) downloads within a specific time period.
	 *
	 * @param   string  $interval  The time interval to use: alltime, year, lastmonth, month, week, day
	 *
	 * @return  int
	 */
	public function getNumDownloads(string $interval): int
	{
		$db = $this->getDatabase();

		$interval = strtolower($interval);
		$allTime  = false;
		$date     = '';

		switch ($interval)
		{
			case 'alltime':
			default:
				$allTime = true;
				break;

			case 'year':
				$year_start = clone Factory::getDate(date('Y-01-01'));
				$year_end   = clone Factory::getDate(date('Y-12-31'));

				$date = $db->q($year_start->toSql()) . " AND " . $db->q($year_end->toSql());
				break;

			case 'lastmonth':
				$month_start = clone Factory::getDate(strtotime("first day of last month"));
				$month_end   = clone Factory::getDate(strtotime("last day of last month"));

				$date = $db->q($month_start->toSql()) . " AND " . $db->q($month_end->toSql());
				break;

			case 'month':
				$month_start = clone Factory::getDate(date('Y-m-01'));
				$month_end   = clone Factory::getDate(date('Y-m-t'));

				$date = $db->q($month_start->toSql()) . "AND " . $db->q($month_end->toSql());
				break;

			case 'week':
				$week_start = clone Factory::getDate(strtotime('Sunday last week'));
				$week_end   = clone Factory::getDate(strtotime('Monday this week'));

				$date = $db->q($week_start->toSql()) . " AND " . $db->q($week_end->toSql());
				break;

			case 'day':
				$day_start = clone Factory::getDate(date('Y-m-d') . ' 00:00:00');
				$day_end   = clone Factory::getDate(date('Y-m-d') . ' 23:59:59');

				$date = $db->q($day_start->toSql()) . " AND " . $db->q($day_end->toSql());
				break;
		}

		$query = DbQuery::create($db)
			->select('COUNT(*)')
			->from($db->qn('#__ars_log') . ' AS ' . $db->qn('l'))
			->where($db->qn('l') . '.' . $db->qn('authorized') . ' = ' . $db->q(1));

		if (!$allTime)
		{
			$query
				->where($db->qn('l') . '.' . $db->qn('accessed_on') . ' BETWEEN ' . $date);
		}

		return (int) ($db->setQuery($query)->loadResult() ?: 0);
	}

	/**
	 * Returns the data for the monthly-daily report of downloads
	 *
	 * @return  array  In the format [[date => numberOfDownloads], ...]
	 * @throws  \Exception
	 */
	public function getMonthlyStats(): array
	{
		$db = $this->getDatabase();

		$now        = clone Factory::getDate();
		$last_month = clone Factory::getDate();
		$last_month->sub(new DateInterval('P35D'));

		$query = DbQuery::create($db)
			->select([
				'DATE(' . $db->qn('accessed_on') . ') AS ' . $db->qn('day'),
				'COUNT(*) AS ' . $db->qn('dl'),
			])
			->from($db->qn('#__ars_log'))
			->where($db->qn('accessed_on') . ' BETWEEN ' . $db->q($last_month->toSql()) . ' AND ' . $db->q($now->toSql()))
			->order($db->qn('accessed_on') . ' ASC');

		if ($db->name === 'pgsql')
		{
			$query->group('EXTRACT(DOY FROM TIMESTAMP accessed_on)');
		}
		else
		{
			$query->group('DAYOFYEAR(' . $db->qn('accessed_on') . ')');
		}

		$data = $db->setQuery($query)->loadAssocList('day') ?: [];

		$nowParts = getdate();
		$today    = mktime(0, 0, 0, $nowParts['mon'], $nowParts['mday'], $nowParts['year']);
		$ret      = [];

		for ($i = 30; $i >= 0; $i--)
		{
			$thisDay       = date('Y-m-d', $today - $i * 86400);
			$ret[$thisDay] = array_key_exists($thisDay, $data) ? $data[$thisDay]['dl'] : 0;
		}

		return $ret;
	}

	/**
	 * The download statistics behind the `v1/ars/statistics` Web Services endpoint.
	 *
	 * Days are UTC calendar days; `downloads` are authorised log rows, `refused` the unauthorised ones. Every interval
	 * is half-open, `[start, end)`. Nothing but counts leaves this method.
	 *
	 * @param   \DateTimeImmutable  $now   The current time (UTC).
	 * @param   string              $from  First day of the daily series, `Y-m-d`.
	 * @param   string              $to    Last day of the daily series, `Y-m-d`.
	 *
	 * @return  array
	 * @since   7.5.3
	 */
	public function getApiStatistics(\DateTimeImmutable $now, string $from, string $to): array
	{
		$utc    = new \DateTimeZone('UTC');
		$now    = $now->setTimezone($utc);
		$sqlFmt = 'Y-m-d H:i:s';
		$isoFmt = 'Y-m-d\TH:i:sP';
		$db     = $this->getDatabase();

		// Daily series: [from 00:00:00, (to + 1 day) 00:00:00)
		$dayFrom   = (new \DateTimeImmutable($from, $utc))->format('Y-m-d') . ' 00:00:00';
		$dayToNext = (new \DateTimeImmutable($to, $utc))->add(new DateInterval('P1D'))->format('Y-m-d') . ' 00:00:00';
		$dayExpr   = 'CAST(' . $db->qn('accessed_on') . ' AS DATE)';

		$query = DbQuery::create($db)
			->select([
				$dayExpr . ' AS ' . $db->qn('day'),
				$db->qn('authorized'),
				'COUNT(*) AS ' . $db->qn('total'),
			])
			->from($db->qn('#__ars_log'))
			->where($db->qn('accessed_on') . ' >= :from')
			->where($db->qn('accessed_on') . ' < :toNext')
			->group([$dayExpr, $db->qn('authorized')])
			->bind(':from', $dayFrom, ParameterType::STRING)
			->bind(':toNext', $dayToNext, ParameterType::STRING);

		$rows = [];

		foreach ($db->setQuery($query)->loadAssocList() ?: [] as $row)
		{
			$rows[] = [
				'day'        => substr((string) $row['day'], 0, 10),
				'authorized' => ((int) $row['authorized']) === 1 ? 1 : 0,
				'total'      => (int) $row['total'],
			];
		}

		// Rolling windows, both inside [now - 8 days, now), counted in one query.
		$windows = DownloadStatistics::windows($now);
		$bounds  = [
			':dayStart'  => $windows['last24Hours'][0]->format($sqlFmt),
			':dayEnd'    => $windows['last24Hours'][1]->format($sqlFmt),
			':weekStart' => $windows['sameTimeLastWeek'][0]->format($sqlFmt),
			':weekEnd'   => $windows['sameTimeLastWeek'][1]->format($sqlFmt),
		];
		$col     = $db->qn('accessed_on');

		$windowQuery = DbQuery::create($db)
			->select([
				$db->qn('authorized'),
				'SUM(CASE WHEN ' . $col . ' >= :dayStart AND ' . $col . ' < :dayEnd THEN 1 ELSE 0 END) AS ' . $db->qn('last24'),
				'SUM(CASE WHEN ' . $col . ' >= :weekStart AND ' . $col . ' < :weekEnd THEN 1 ELSE 0 END) AS ' . $db->qn('lastweek'),
			])
			->from($db->qn('#__ars_log'))
			->where($col . ' >= :scanStart')
			->where($col . ' < :scanEnd')
			->group($db->qn('authorized'))
			->bind(':dayStart', $bounds[':dayStart'], ParameterType::STRING)
			->bind(':dayEnd', $bounds[':dayEnd'], ParameterType::STRING)
			->bind(':weekStart', $bounds[':weekStart'], ParameterType::STRING)
			->bind(':weekEnd', $bounds[':weekEnd'], ParameterType::STRING)
			->bind(':scanStart', $bounds[':weekStart'], ParameterType::STRING)
			->bind(':scanEnd', $bounds[':dayEnd'], ParameterType::STRING);

		$counts = ['last24' => [0, 0], 'lastweek' => [0, 0]];

		foreach ($db->setQuery($windowQuery)->loadAssocList() ?: [] as $row)
		{
			$index = ((int) $row['authorized']) === 1 ? 0 : 1;

			$counts['last24'][$index]   += (int) $row['last24'];
			$counts['lastweek'][$index] += (int) $row['lastweek'];
		}

		$window = static fn(string $name, string $key): array => [
			'from'      => $windows[$name][0]->format($isoFmt),
			'to'        => $windows[$name][1]->format($isoFmt),
			'downloads' => $counts[$key][0],
			'refused'   => $counts[$key][1],
		];

		return [
			'generated' => $now->format($isoFmt),
			'range'     => ['from' => $from, 'to' => $to],
			'daily'     => DownloadStatistics::daily($from, $to, $rows),
			'recent'    => [
				'last24Hours'      => $window('last24Hours', 'last24'),
				'sameTimeLastWeek' => $window('sameTimeLastWeek', 'lastweek'),
			],
		];
	}
}