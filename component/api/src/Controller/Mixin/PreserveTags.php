<?php
/**
 * @package   AkeebaReleaseSystem
 * @copyright Copyright (c)2010-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU General Public License version 3, or later
 */

namespace Akeeba\Component\ARS\Api\Controller\Mixin;

defined('_JEXEC') || die;

use Joomla\CMS\Helper\TagsHelper;

/**
 * Keeps a record's tags when a PATCH request does not mention them.
 *
 * Joomla's ApiController::save() sets `tags` to an empty list when it is missing, which removes all of the record's tags.
 * Joomla's own API controllers for taggable content work around it the same way.
 *
 * @since  7.5.3
 */
trait PreserveTags
{
	/**
	 * The UCM type alias of the records this controller saves, e.g. com_ars.category.
	 *
	 * @return  string
	 * @since   7.5.3
	 */
	abstract protected function getTagsTypeAlias(): string;

	protected function preprocessSaveData(array $data): array
	{
		// An explicit `tags` key, even an empty one, is the client's intent and is left alone.
		if ($this->input->getMethod() !== 'PATCH' || array_key_exists('tags', $data))
		{
			return $data;
		}

		$tagIds       = (new TagsHelper())->getTagIds($data['id'], $this->getTagsTypeAlias());
		$data['tags'] = array_values(array_filter(explode(',', (string) $tagIds)));

		return $data;
	}
}
