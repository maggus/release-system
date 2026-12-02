<?php
/**
 * @package   AkeebaReleaseSystem
 * @copyright Copyright (c)2010-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU General Public License version 3, or later
 */

namespace Akeeba\Component\ARS\Api\View\Statistics;

defined('_JEXEC') || die;

use Joomla\CMS\MVC\View\JsonApiView as BaseJsonApiView;

/**
 * The download statistics resource: type `statistics`, id `current`.
 *
 * StatisticsController passes the item built by ControlpanelModel::getApiStatistics(); these are its attributes.
 *
 * @since  7.5.3
 */
class JsonapiView extends BaseJsonApiView
{
	/**
	 * The fields to render for single item display tasks.
	 *
	 * @var    array
	 * @since  7.5.3
	 */
	protected $fieldsToRenderItem = [
		'generated',
		'range',
		'daily',
		'recent',
	];
}
