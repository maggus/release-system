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
 * Regression for GitHub issue #257: saving a category or release without saying anything about its tags removed
 * them. This happened in the Bleeding Edge scan, and in JSON:API PATCH requests which did not send `tags`.
 *
 * @since 7.5.3
 */
#[Group('regression')]
class TagPreservationTest extends AbstractE2ETestCase
{
	private const MARKER = 'E2E-ISSUE-257';

	private string $directory = '';

	protected function tearDown(): void
	{
		$categoryIds = $this->db()->column(
			'SELECT id FROM `#__ars_categories` WHERE title LIKE ?',
			[self::MARKER . '%']
		);

		foreach ($categoryIds as $categoryId)
		{
			$releaseIds = $this->db()->column('SELECT id FROM `#__ars_releases` WHERE category_id = ?', [$categoryId]);

			foreach ($releaseIds as $releaseId)
			{
				$this->removeTagData('com_ars.release', (int) $releaseId);
				$this->db()->query('DELETE FROM `#__ars_items` WHERE release_id = ?', [$releaseId]);
			}

			$this->removeTagData('com_ars.category', (int) $categoryId);
			$this->db()->query('DELETE FROM `#__ars_releases` WHERE category_id = ?', [$categoryId]);
			$this->db()->query('DELETE FROM `#__assets` WHERE name = ?', ['com_ars.category.' . $categoryId]);
			$this->db()->query('DELETE FROM `#__ars_categories` WHERE id = ?', [$categoryId]);
		}

		// The tag itself is left in place: #__tags is a nested set and deleting a row by hand corrupts it.

		if ($this->directory !== '')
		{
			$this->cli()->run(['rm', '-rf', $this->directory]);
		}

		parent::tearDown();
	}

	public function testScanningKeepsTheCategoryTags(): void
	{
		$tagId      = $this->createTag();
		$categoryId = $this->createBleedingEdgeCategory([$tagId]);

		$this->assertSame(
			[$tagId], $this->tagIds('com_ars.category', $categoryId),
			'Test setup failed: the category was saved without its tag.'
		);

		$this->addVersionFile('1.0.0', 'first.bin');
		$this->visitReleases($categoryId);

		$this->assertNotNull($this->releaseId($categoryId, '1.0.0'), 'The scan did not create the release.');
		$this->assertSame(
			[$tagId], $this->tagIds('com_ars.category', $categoryId),
			'The Bleeding Edge scan removed the category\'s tags.'
		);
	}

	public function testRefreshingAReleaseKeepsItsTags(): void
	{
		$tagId      = $this->createTag();
		$categoryId = $this->createBleedingEdgeCategory([]);

		$this->addVersionFile('1.0.0', 'first.bin', '2 hours ago');
		$this->visitReleases($categoryId);

		$releaseId = $this->releaseId($categoryId, '1.0.0');
		$this->assertNotNull($releaseId, 'The scan did not create the release.');

		$this->tagRelease($categoryId, $releaseId, $tagId);

		$this->assertSame(
			[$tagId], $this->tagIds('com_ars.release', $releaseId),
			'Test setup failed: the release was saved without its tag.'
		);

		// A new file in the existing version folder, and a touched category folder so the scan runs again.
		$this->addVersionFile('1.0.0', 'second.bin', 'now + 1 minute');
		$this->visitReleases($categoryId);

		$this->assertSame(
			2,
			(int) $this->db()->value('SELECT COUNT(*) FROM `#__ars_items` WHERE release_id = ?', [$releaseId]),
			'The release was not refreshed by the second scan.'
		);
		$this->assertSame(
			[$tagId], $this->tagIds('com_ars.release', $releaseId),
			'The Bleeding Edge scan removed the release\'s tags.'
		);
	}

	public static function taggableTypeProvider(): array
	{
		return [
			'category' => ['categories', 'com_ars.category', ['description' => 'Patched']],
			'release'  => ['releases', 'com_ars.release', ['notes' => 'Patched']],
		];
	}

	#[DataProvider('taggableTypeProvider')]
	public function testApiPatchWithoutTagsKeepsThem(string $route, string $typeAlias, array $patch): void
	{
		[$id, $tagId] = $this->createTaggedRecord($typeAlias);

		$this->apiPatch($route, $id, $patch);

		$this->assertSame(
			[$tagId], $this->tagIds($typeAlias, $id),
			'A JSON:API PATCH which did not mention the tags removed them.'
		);
	}

	/**
	 * Preserving omitted tags must not stop a client from changing or removing them.
	 */
	#[DataProvider('taggableTypeProvider')]
	public function testApiPatchWithTagsReplacesOrRemovesThem(string $route, string $typeAlias, array $patch): void
	{
		[$id] = $this->createTaggedRecord($typeAlias);
		$otherTagId = $this->createTag();

		$this->apiPatch($route, $id, $patch + ['tags' => [$otherTagId]]);

		$this->assertSame([$otherTagId], $this->tagIds($typeAlias, $id), 'The PATCH did not replace the tags.');

		$this->apiPatch($route, $id, ['tags' => []]);

		$this->assertSame([], $this->tagIds($typeAlias, $id), 'The PATCH with an empty list did not remove the tags.');
	}

	/**
	 * Creates a category or a release carrying one tag.
	 *
	 * @return  int[]  The record ID and the tag ID
	 */
	private function createTaggedRecord(string $typeAlias): array
	{
		$tagId = $this->createTag();

		if ($typeAlias === 'com_ars.category')
		{
			$id = $this->createBleedingEdgeCategory([$tagId]);
		}
		else
		{
			$categoryId = $this->createBleedingEdgeCategory([]);

			$this->addVersionFile('1.0.0', 'first.bin', '2 hours ago');
			$this->visitReleases($categoryId);

			$id = $this->releaseId($categoryId, '1.0.0');
			$this->assertNotNull($id, 'The scan did not create the release.');

			$this->tagRelease($categoryId, $id, $tagId);
		}

		$this->assertSame(
			[$tagId], $this->tagIds($typeAlias, $id),
			'Test setup failed: the record was saved without its tag.'
		);

		return [$id, $tagId];
	}

	private function apiPatch(string $route, int $id, array $body): void
	{
		$response = $this->guest()->request(
			'PATCH',
			$this->apiUrl('v1/ars/' . $route . '/' . $id),
			json_encode($body),
			[
				'Accept'         => 'application/vnd.api+json',
				'Content-Type'   => 'application/json',
				'X-Joomla-Token' => static::$fixtures->apiToken('manager'),
			]
		);

		$this->assertStatus(200, $response, 'The PATCH request failed.');
	}

	private function createTag(): int
	{
		$admin = $this->superUser();
		$token = $admin->fetchToken('administrator/index.php?option=com_tags&view=tags');
		$alias = 'e2e-issue-257-' . uniqid();

		$admin->followRedirects = false;
		$response               = $admin->post('administrator/index.php?option=com_tags&layout=edit&id=0', [
			'jform' => [
				'id'          => '0',
				'parent_id'   => '1',
				'title'       => $alias,
				'alias'       => $alias,
				'description' => '',
				'published'   => '1',
				'access'      => '1',
				'language'    => '*',
			],
			'task'  => 'tag.save',
			$token  => 1,
		]);

		$this->assertTrue($response->isRedirect(), "Creating the tag failed.\n" . $response->summary());

		$tagId = (int) $this->db()->value('SELECT id FROM `#__tags` WHERE alias = ?', [$alias]);
		$this->assertGreaterThan(0, $tagId, 'The tag was not created.');

		return $tagId;
	}

	private function createBleedingEdgeCategory(array $tags): int
	{
		$suffix          = uniqid();
		$this->directory = 'arsrepo/e2e-issue257-' . $suffix;
		$alias           = 'e2e-issue-257-' . $suffix;

		[$exitCode, $output] = $this->cli()->run(['mkdir', '-p', $this->directory]);
		$this->assertSame(0, $exitCode, "Could not create the fixture directory.\n" . $output);

		$admin = $this->superUser();
		$token = $admin->fetchToken($this->adminUrl(['view' => 'categories']));

		$jform = [
			'id'                => '0',
			'title'             => self::MARKER . ' ' . $suffix,
			'alias'             => $alias,
			'type'              => 'bleedingedge',
			'directory'         => $this->directory,
			'access'            => '1',
			'show_unauth_links' => '0',
			'is_supported'      => '1',
			'language'          => '*',
			'published'         => '1',
		];

		if ($tags !== [])
		{
			$jform['tags'] = $tags;
		}

		$admin->followRedirects = false;
		$response               = $admin->post($this->adminUrl([]), [
			'jform' => $jform,
			'task'  => 'category.save',
			$token  => 1,
		]);

		$this->assertTrue($response->isRedirect(), "Creating the category failed.\n" . $response->summary());

		$categoryId = (int) $this->db()->value('SELECT id FROM `#__ars_categories` WHERE alias = ?', [$alias]);
		$this->assertGreaterThan(0, $categoryId, 'The Bleeding Edge category was not created.');

		return $categoryId;
	}

	private function tagRelease(int $categoryId, int $releaseId, int $tagId): void
	{
		$release = $this->db()->row('SELECT * FROM `#__ars_releases` WHERE id = ?', [$releaseId]);
		$admin   = $this->superUser();
		$token   = $admin->fetchToken($this->adminUrl(['view' => 'releases']));

		// Open the edit form first: Joomla refuses to save a record which was not "held" for editing.
		$admin->followRedirects = true;
		$admin->get($this->adminUrl(['task' => 'release.edit', 'id' => $releaseId]));

		$admin->followRedirects = false;
		$response               = $admin->post($this->adminUrl(['layout' => 'edit', 'id' => $releaseId]), [
			'jform' => [
				'id'          => (string) $releaseId,
				'category_id' => (string) $categoryId,
				'version'     => $release['version'],
				'alias'       => $release['alias'],
				'maturity'    => $release['maturity'],
				'access'      => (string) $release['access'],
				'created'     => $release['created'],
				'modified'    => $release['modified'],
				'language'    => $release['language'],
				'published'   => '1',
				'tags'        => [$tagId],
			],
			'task'  => 'release.save',
			$token  => 1,
		]);

		$this->assertTrue($response->isRedirect(), "Saving the release failed.\n" . $response->summary());
	}

	private function addVersionFile(string $version, string $file, string $mtime = 'now'): void
	{
		$versionDir = $this->directory . '/' . $version;

		[$exitCode, $output] = $this->cli()->run([
			'sh', '-c',
			sprintf(
				'mkdir -p %1$s && echo %2$s > %3$s && touch -d %4$s %3$s %1$s %5$s',
				escapeshellarg($versionDir),
				escapeshellarg(self::MARKER . ' ' . $file),
				escapeshellarg($versionDir . '/' . $file),
				escapeshellarg($mtime),
				escapeshellarg($this->directory)
			),
		]);

		$this->assertSame(0, $exitCode, "Could not seed the fixture file.\n" . $output);
	}

	private function visitReleases(int $categoryId): void
	{
		$response = $this->guest()->get($this->siteUrl(['view' => 'releases', 'category_id' => $categoryId]));

		$this->assertStatus(200, $response, 'The releases view did not render.');
	}

	private function releaseId(int $categoryId, string $version): ?int
	{
		$row = $this->db()->row(
			'SELECT id FROM `#__ars_releases` WHERE category_id = ? AND version = ?',
			[$categoryId, $version]
		);

		return $row === null ? null : (int) $row['id'];
	}

	private function tagIds(string $typeAlias, int $itemId): array
	{
		return array_map('intval', $this->db()->column(
			'SELECT tag_id FROM `#__contentitem_tag_map` WHERE type_alias = ? AND content_item_id = ? ORDER BY tag_id',
			[$typeAlias, $itemId]
		));
	}

	private function removeTagData(string $typeAlias, int $itemId): void
	{
		$this->db()->query(
			'DELETE FROM `#__contentitem_tag_map` WHERE type_alias = ? AND content_item_id = ?',
			[$typeAlias, $itemId]
		);
		$this->db()->query(
			'DELETE FROM `#__ucm_base` WHERE ucm_id IN (SELECT core_content_id FROM `#__ucm_content` WHERE core_type_alias = ? AND core_content_item_id = ?)',
			[$typeAlias, $itemId]
		);
		$this->db()->query(
			'DELETE FROM `#__ucm_content` WHERE core_type_alias = ? AND core_content_item_id = ?',
			[$typeAlias, $itemId]
		);
	}
}
