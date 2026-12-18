<?php

namespace MemberJourney\Admin\Controller;

use XF\Admin\Controller\AbstractController;
use XF\Mvc\ParameterBag;

class Journey extends AbstractController
{
	protected function preDispatchController($action, ParameterBag $params)
	{
		$visitor = \XF::visitor();
		if (!$visitor->hasAdminPermission('memberJourney') && !$visitor->hasAdminPermission('user'))
		{
			throw $this->exception($this->noPermission());
		}
	}

	public function actionIndex()
	{
		$repo = $this->getJourneyRepo();
		$lists = $repo->getLists();

		$stats = $repo->getListStats();
		$awards = $this->getAwardTitles();

		$blocks = [];
		foreach ($lists AS $listId => $list)
		{
			$blocks[] = [
				'list' => $list,
				'steps' => $repo->findStepsForList($listId, false)->fetch(),
				'stats' => \XF::phrase('mj_x_started_y_completed', [
					'started' => \XF::language()->numberFormat($stats[$listId]['started'] ?? 0),
					'completed' => \XF::language()->numberFormat($stats[$listId]['completed'] ?? 0),
				]),
				'award' => isset($awards[$list->award_id])
					? \XF::phrase('mj_award_x', ['award' => $awards[$list->award_id]])
					: '',
			];
		}

		/** @var \MemberJourney\Repository\Lapsed $lapsedRepo */
		$lapsedRepo = $this->repository('MemberJourney:Lapsed');

		return $this->view('MemberJourney:Journey\Index', 'mj_journey_index', [
			'blocks' => $blocks,
			'lapsedStats' => $lapsedRepo->getLapsedStats(),
			'lapsedTools' => $this->getLapsedToolTitles(),
		]);
	}

	// ################################ LISTS ################################

	public function actionEditList()
	{
		$list = $this->assertListExists($this->filter('list_id', 'str'));

		return $this->view('MemberJourney:Journey\EditList', 'mj_list_edit', [
			'list' => $list,
			'awards' => $this->getAwardTitles(),
			'awardsAvailable' => \XF::isAddOnActive('MemberAwards'),
		]);
	}

	public function actionSaveList()
	{
		$this->assertPostOnly();

		$list = $this->assertListExists($this->filter('list_id', 'str'));

		$input = $this->filter([
			'title' => 'str',
			'description' => 'str',
			'active' => 'bool',
			'offer_days' => 'uint',
			'inactive_days' => 'uint',
			'award_id' => 'uint',
			'progress_text' => 'str',
			'complete_message' => 'str',
		]);
		if (!$list->isReturnList())
		{
			unset($input['inactive_days']);
		}

		$this->formAction()->basicEntitySave($list, $input)->run();

		return $this->redirect($this->buildLink('member-journey') . $this->buildLinkHash('list-' . $list->list_id));
	}

	// ################################ STEPS ################################

	protected function stepAddEdit(\MemberJourney\Entity\Step $step)
	{
		return $this->view('MemberJourney:Step\Edit', 'mj_step_edit', [
			'step' => $step,
			'lists' => $this->getJourneyRepo()->getLists(),
			'criteria' => $this->getJourneyRepo()->getCriteria(),
		]);
	}

	public function actionAdd()
	{
		/** @var \MemberJourney\Entity\Step $step */
		$step = $this->em()->create('MemberJourney:Step');
		$listId = $this->filter('list_id', 'str');
		$step->list_id = $listId === 'return' ? 'return' : 'new';
		$step->criterion = 'threads';

		$max = $this->app->db()->fetchOne('SELECT MAX(display_order) FROM xf_mj_step WHERE list_id = ?', $step->list_id);
		$step->display_order = intval($max) + 10;

		return $this->stepAddEdit($step);
	}

	public function actionEdit(ParameterBag $params)
	{
		return $this->stepAddEdit($this->assertStepExists($params->step_id));
	}

	public function actionSave(ParameterBag $params)
	{
		$this->assertPostOnly();

		$step = $params->step_id
			? $this->assertStepExists($params->step_id)
			: $this->em()->create('MemberJourney:Step');

		$input = $this->filter([
			'list_id' => 'str',
			'title' => 'str',
			'description' => 'str',
			'done_message' => 'str',
			'icon' => 'str',
			'xp' => 'uint',
			'criterion' => 'str',
			'target' => 'uint',
			'button_text' => 'str',
			'button_url' => 'str',
			'can_skip' => 'bool',
			'display_order' => 'uint',
			'active' => 'bool',
		]);
		$input['list_id'] = $input['list_id'] === 'return' ? 'return' : 'new';
		$input['target'] = max(1, $input['target']);

		$this->formAction()->basicEntitySave($step, $input)->run();

		return $this->redirect($this->buildLink('member-journey') . $this->buildLinkHash('step-' . $step->step_id));
	}

	public function actionDelete(ParameterBag $params)
	{
		$step = $this->assertStepExists($params->step_id);

		/** @var \XF\ControllerPlugin\Delete $plugin */
		$plugin = $this->plugin('XF:Delete');
		return $plugin->actionDelete(
			$step,
			$this->buildLink('member-journey/delete', $step),
			$this->buildLink('member-journey/edit', $step),
			$this->buildLink('member-journey'),
			$step->title
		);
	}

	public function actionToggle()
	{
		/** @var \XF\ControllerPlugin\Toggle $plugin */
		$plugin = $this->plugin('XF:Toggle');
		return $plugin->actionToggle('MemberJourney:Step', 'active');
	}

	// ############################ LAPSED MEMBERS ############################

	public function actionLapsed()
	{
		/** @var \MemberJourney\Repository\Lapsed $repo */
		$repo = $this->repository('MemberJourney:Lapsed');

		$show = $this->filter('show', 'str') === 'quiet' ? 'quiet' : 'away';
		$page = $this->filterPage();
		$perPage = 50;

		$members = $repo->getLapsedMembers($show, $page, $perPage, $total);

		return $this->view('MemberJourney:Journey\Lapsed', 'mj_lapsed_list', [
			'members' => $members,
			'show' => $show,
			'page' => $page,
			'perPage' => $perPage,
			'total' => $total,
			'stats' => $repo->getLapsedStats(),
		]);
	}

	/**
	 * Settings for the lapsed members category. They are ordinary XenForo options, shown here so they
	 * sit next to the other lists.
	 */
	/**
	 * Option ids per lapsed members tool. Each row on the Member journey page opens its own settings.
	 */
	protected function getLapsedToolOptions()
	{
		return [
			'nudges' => ['mjNudgesTitle', 'mjNudgesEnabled', 'mjLapsedMinPosts', 'mjLapsedDays'],
			'anniversary' => ['mjAnniversaryTitle', 'mjAnniversaryText', 'mjAnniversaryEnabled', 'mjAnniversaryMinPosts'],
			'email' => ['mjEmailTitle', 'mjEmailText', 'mjEmailEnabled', 'mjEmailAwayDays', 'mjEmailMaxAwayDays',
				'mjEmailMax', 'mjEmailGapDays', 'mjEmailBatch', 'mjLapsedMinPosts'],
			'award' => ['mjBackAwardTitle', 'mjBackAwardId', 'mjLapsedMinPosts', 'mjLapsedDays'],
		];
	}

	/**
	 * Settings for the lapsed members category. They are ordinary XenForo options, shown here so they
	 * sit next to the other lists.
	 */
	public function actionLapsedSettings()
	{
		$tools = $this->getLapsedToolOptions();
		$tool = $this->filter('tool', 'str');
		if (isset($tools[$tool]))
		{
			$optionIds = $tools[$tool];
		}
		else
		{
			$tool = '';
			$optionIds = array_values(array_unique(array_merge(...array_values($tools))));
		}

		$options = $this->em()->findByIds('XF:Option', $optionIds);

		if ($this->isPost())
		{
			$input = $this->filter('options', 'array');
			$values = [];
			foreach ($options AS $id => $option)
			{
				if (array_key_exists($id, $input))
				{
					$values[$id] = $input[$id];
				}
				else if ($option->data_type === 'boolean')
				{
					// An unticked checkbox sends nothing.
					$values[$id] = 0;
				}
			}
			$this->repository('XF:Option')->updateOptions($values);

			return $this->redirect($this->buildLink('member-journey') . '#lapsed');
		}

		$ordered = [];
		foreach ($optionIds AS $id)
		{
			if (isset($options[$id]))
			{
				$ordered[] = $options[$id];
			}
		}

		return $this->view('MemberJourney:Journey\LapsedSettings', 'mj_lapsed_settings', [
			'options' => $ordered,
			'tool' => $tool,
			'title' => $tool ? $this->getLapsedToolTitles()[$tool] : \XF::phrase('mj_lapsed_members'),
		]);
	}

	protected function getLapsedToolTitles()
	{
		$options = $this->options();
		$pick = function ($value, $phrase)
		{
			$value = trim(strval($value));
			return $value !== '' ? $value : \XF::phrase($phrase);
		};
		return [
			'nudges' => $pick($options->mjNudgesTitle, 'mj_lapsed_nudges'),
			'anniversary' => $pick($options->mjAnniversaryTitle, 'mj_lapsed_anniversaries'),
			'email' => $pick($options->mjEmailTitle, 'mj_lapsed_email'),
			'award' => $pick($options->mjBackAwardTitle, 'mj_lapsed_back_award'),
		];
	}

	/**
	 * Writes this add-on's Russian phrases into the installed Russian language(s) again.
	 */
	public function actionTranslations()
	{
		$this->assertPostOnly();

		$written = \MemberJourney\Translations\Installer::install();
		$languages = $this->finder('XF:Language')->fetch();
		$matched = [];
		foreach ($languages AS $language)
		{
			if (stripos($language->language_code, 'ru') === 0
				|| mb_stripos($language->title, 'русск') !== false
				|| stripos($language->title, 'russian') !== false)
			{
				$matched[] = $language->title . ' (' . $language->language_code . ')';
			}
		}

		return $this->message(\XF::phrase('mj_translations_result', [
			'count' => $written,
			'languages' => $matched ? implode(', ', $matched) : '-',
		]));
	}

	// ################################ MEMBERS ################################

	/**
	 * Start (or restart) a list for a member, for example to try it on your own account.
	 */
	public function actionStart()
	{
		$repo = $this->getJourneyRepo();

		if ($this->isPost())
		{
			$username = $this->filter('username', 'str');
			$listId = $this->filter('list_id', 'str') === 'return' ? 'return' : 'new';

			/** @var \XF\Entity\User $user */
			$user = $this->em()->findOne('XF:User', ['username' => $username]);
			if (!$user)
			{
				return $this->error(\XF::phrase('requested_user_not_found'));
			}

			$journey = $repo->startJourney($user, $listId);
			$repo->evaluateJourney($journey, false);

			return $this->redirect($this->buildLink('member-journey'), \XF::phrase('mj_journey_started_for_x', ['name' => $user->username]));
		}

		return $this->view('MemberJourney:Journey\Start', 'mj_journey_start', [
			'lists' => $repo->getLists(),
			'username' => \XF::visitor()->username,
		]);
	}

	// ################################ HELPERS ################################

	protected function getAwardTitles()
	{
		if (!\XF::isAddOnActive('MemberAwards'))
		{
			return [];
		}
		return $this->app->db()->fetchPairs('SELECT award_id, title FROM xf_ma_award ORDER BY display_order, award_id');
	}

	/**
	 * @return \MemberJourney\Entity\JourneyList
	 */
	protected function assertListExists($id)
	{
		return $this->assertRecordExists('MemberJourney:JourneyList', $id, null, 'mj_requested_list_not_found');
	}

	/**
	 * @return \MemberJourney\Entity\Step
	 */
	protected function assertStepExists($id)
	{
		return $this->assertRecordExists('MemberJourney:Step', $id, null, 'mj_requested_step_not_found');
	}

	/**
	 * @return \MemberJourney\Repository\Journey
	 */
	protected function getJourneyRepo()
	{
		return $this->repository('MemberJourney:Journey');
	}
}
