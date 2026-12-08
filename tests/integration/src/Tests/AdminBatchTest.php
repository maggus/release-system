<?php
/**
 * @package   AkeebaReleaseSystem
 * @copyright Copyright (c)2010-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU General Public License version 3, or later
 */

namespace Akeeba\ARS\IntegrationTest\Tests;

defined('_JEXEC') or die;

use Akeeba\ARS\IntegrationTest\AbstractE2ETestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Back-end batch processing of several records at once, submitted exactly as the list views' Batch
 * dialog submits it.
 *
 * @since 7.5.3
 */
#[Group('batch')]
class AdminBatchTest extends AbstractE2ETestCase
{
	private const MARKER = 'E2E-BATCH-TEST';

	protected function tearDown(): void
	{
		$this->db()->query('DELETE FROM `#__ars_items` WHERE title LIKE ?', [self::MARKER . '%']);
		$this->db()->query('DELETE FROM `#__ars_releases` WHERE version LIKE ?', [self::MARKER . '%']);

		parent::tearDown();
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 * @since  7.5.3
	 */
	public static function batchViewProvider(): array
	{
		return [
			'Items'    => ['item', 'items', '#__ars_items'],
			'Releases' => ['release', 'releases', '#__ars_releases'],
		];
	}

	/**
	 * Changing the access level of several records in one batch changes every one of them and lands
	 * back on the list view, instead of an error page.
	 *
	 * @since 7.5.3
	 */
	#[DataProvider('batchViewProvider')]
	public function testBatchAccessChangesEverySelectedRecord(string $controller, string $listView, string $table): void
	{
		$admin = $this->superUser();
		$ids   = [$this->createRecord($controller), $this->createRecord($controller)];

		$token = $admin->getFormToken($admin->get($this->adminUrl(['view' => $listView]))->body);
		$this->assertNotNull($token, sprintf('No anti-CSRF token found on the %s list view.', $listView));

		$newAccess = (int) static::$fixtures->viewLevelId('secret');

		$admin->followRedirects = false;
		$response = $admin->post($this->adminUrl(['view' => $listView]), [
			'task'       => $controller . '.batch',
			'cid'        => array_map('strval', $ids),
			'batch'      => $this->batchFields($controller, $newAccess),
			'boxchecked' => (string) count($ids),
			$token       => 1,
		]);

		$this->assertTrue(
			$response->isRedirect(),
			sprintf('%s.batch did not redirect back to the list view.', $controller) . "\n" . $response->summary()
		);

		foreach ($ids as $id)
		{
			$this->assertSame(
				$newAccess,
				(int) $this->db()->value(sprintf('SELECT access FROM `%s` WHERE id = ?', $table), [$id]),
				sprintf('%s.batch did not change the access level of record #%d.', $controller, $id)
			);
		}

		$admin->followRedirects = true;
		$listPage = $admin->get((string) $response->getLocation());

		$this->assertStringContainsString(
			'Batch process completed.',
			$listPage->body,
			sprintf('%s.batch did not report success.', $controller)
		);
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 * @since  7.5.3
	 */
	public static function failingBatchProvider(): array
	{
		return [
			'Items'    => ['item', 'items', 'You must specify a unique title'],
			'Releases' => ['release', 'releases', 'This version already exists'],
		];
	}

	/**
	 * When a record fails its table check() mid-batch — here two records sharing a title (items) or a
	 * version (releases), as data written outside the edit form can — the batch lands back on the list
	 * view with the reason, instead of Joomla's error page.
	 *
	 * Regression: on Joomla 6 the models re-threw the failure as `throw new $e`, a NEW, empty exception,
	 * which escaped FormController::batch() and showed an error page reading only "0".
	 *
	 * @since 7.5.3
	 */
	#[DataProvider('failingBatchProvider')]
	public function testFailedBatchReportsTheReasonOnTheListView(string $controller, string $listView, string $reason): void
	{
		$admin     = $this->superUser();
		$duplicate = self::MARKER . ' duplicate ' . uniqid();
		$ids       = [$this->createRecord($controller, $duplicate), $this->createRecord($controller, $duplicate)];

		$token = $admin->getFormToken($admin->get($this->adminUrl(['view' => $listView]))->body);
		$this->assertNotNull($token, sprintf('No anti-CSRF token found on the %s list view.', $listView));

		$admin->followRedirects = false;
		$response = $admin->post($this->adminUrl(['view' => $listView]), [
			'task'       => $controller . '.batch',
			'cid'        => array_map('strval', $ids),
			'batch'      => $this->batchFields($controller, (int) static::$fixtures->viewLevelId('secret')),
			'boxchecked' => (string) count($ids),
			$token       => 1,
		]);

		$this->assertTrue(
			$response->isRedirect(),
			sprintf('A failed %s.batch did not redirect back to the list view.', $controller) . "\n" . $response->summary()
		);
		$this->assertStringContainsString(
			'view=' . $listView,
			(string) $response->getLocation(),
			sprintf('A failed %s.batch redirected somewhere other than the list view.', $controller)
		);

		$admin->followRedirects = true;
		$listPage = $admin->get((string) $response->getLocation());

		$this->assertStringContainsString(
			'Batch process failed with following error: ' . $reason,
			$listPage->body,
			sprintf('A failed %s.batch did not tell the user why.', $controller)
		);
	}

	/**
	 * The batch[] fields the list view's Batch dialog posts when only the access level is chosen.
	 *
	 * @since 7.5.3
	 */
	private function batchFields(string $controller, int $access): array
	{
		$fields = [
			'language_id'   => '',
			'assetgroup_id' => (string) $access,
		];

		$fields[$controller === 'item' ? 'release_id' : 'category_id'] = '';
		$fields['move_copy']                                           = 'm';

		return $fields;
	}

	/**
	 * A throwaway record, with every column the edit form would have filled in. Written straight to the
	 * database, so a $label shared by two records bypasses the uniqueness rules of the table check().
	 *
	 * @param   string       $controller  item or release
	 * @param   string|null  $label       The item title or release version; unique when omitted.
	 *
	 * @since 7.5.3
	 */
	private function createRecord(string $controller, ?string $label = null): int
	{
		$unique = uniqid();
		$label  ??= self::MARKER . ' ' . $unique;

		if ($controller === 'release')
		{
			return $this->db()->insert('#__ars_releases', [
				'category_id' => static::$fixtures->categoryId('public'),
				'version'     => $label,
				'alias'       => 'e2e-batch-test-' . $unique,
				'maturity'    => 'stable',
				'access'      => 1,
				'ordering'    => 0,
				'published'   => 1,
				'language'    => '*',
			]);
		}

		// Hashes and size are filled in, so the item's check() does not try to download the link.
		return $this->db()->insert('#__ars_items', [
			'release_id'  => static::$fixtures->releaseId('publicStable'),
			'title'       => $label,
			'alias'       => 'e2e-batch-test-' . $unique,
			'description' => '',
			'type'        => 'link',
			'url'         => 'https://example.test/e2e-batch-test-' . $unique . '.zip',
			'md5'         => str_repeat('0', 32),
			'sha1'        => str_repeat('0', 40),
			'sha256'      => str_repeat('0', 64),
			'sha384'      => str_repeat('0', 96),
			'sha512'      => str_repeat('0', 128),
			'filesize'    => 1,
			'access'      => 1,
			'ordering'    => 0,
			'published'   => 1,
			'language'    => '*',
		]);
	}
}
