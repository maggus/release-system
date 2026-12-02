<?php
/**
 * @package   AkeebaReleaseSystem
 * @copyright Copyright (c)2010-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   GNU General Public License version 3, or later
 */

namespace Akeeba\Component\ARS\Api\Controller;

defined('_JEXEC') || die;

use Akeeba\Component\ARS\Administrator\Helper\DownloadStatistics;
use Akeeba\Component\ARS\Administrator\Model\ControlpanelModel;
use Akeeba\Component\ARS\Api\Controller\Mixin\AssertApiAccess;
use Akeeba\Component\ARS\Api\View\Statistics\JsonapiView;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\ApiController;
use Tobscure\JsonApi\Exception\InvalidParameterException;

/**
 * Web Services: daily download counts and the last 24 hours against the same time a week earlier
 * (GET v1/ars/statistics).
 *
 * Read only. Query parameters, both optional: `from` and `to`, the first and last day of the daily series,
 * YYYY-MM-DD, UTC. Default: the last seven days, ending today.
 *
 * @since  7.5.3
 */
class StatisticsController extends ApiController
{
	use AssertApiAccess;

	/**
	 * The content type of the item.
	 *
	 * @var    string
	 * @since  7.5.3
	 */
	protected $contentType = 'statistics';

	/**
	 * The default view for the display method.
	 *
	 * @var    string
	 * @since  7.5.3
	 */
	protected $default_view = 'statistics';

	/**
	 * Answers the statistics resource.
	 *
	 * Does not use the parent's implementation, which would look for a model named after the content type.
	 *
	 * @param   mixed  $id  Ignored: there is only one statistics resource.
	 *
	 * @return  static
	 * @throws  InvalidParameterException  A malformed or out-of-bounds query parameter (HTTP 400).
	 * @since   7.5.3
	 */
	public function displayItem($id = null)
	{
		$this->assertCanManage();

		$now  = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$from = $this->input->get('from', null, 'raw');
		$to   = $this->input->get('to', null, 'raw');

		try
		{
			// A non-string value (e.g. from[]=x) is a bad date, not a type error.
			[$from, $to] = DownloadStatistics::range(
				$from === null || \is_string($from) ? $from : '-',
				$to === null || \is_string($to) ? $to : '-',
				$now
			);
		}
		catch (\InvalidArgumentException $e)
		{
			// The API application does not load the component's language, which lives in the administrator.
			$this->app->getLanguage()->load('com_ars', JPATH_ADMINISTRATOR);

			throw new InvalidParameterException(Text::_($e->getMessage()));
		}

		/** @var ControlpanelModel $model */
		$model = $this->getModel('Controlpanel', 'Administrator', ['ignore_request' => true]);

		if (!$model instanceof ControlpanelModel)
		{
			throw new \RuntimeException(Text::sprintf('JLIB_APPLICATION_ERROR_MODEL_CREATE', 'Controlpanel'));
		}

		/** @var JsonapiView $view */
		$view = $this->getView(
			$this->default_view,
			$this->app->getDocument()->getType(),
			'',
			['base_path' => $this->basePath, 'layout' => 'default', 'contentType' => $this->contentType]
		);

		$view->setModel($model, true);
		$view->setDocument($this->app->getDocument());
		$view->displayItem((object) array_merge(['id' => 'current'], $model->getApiStatistics($now, $from, $to)));

		return $this;
	}
}
