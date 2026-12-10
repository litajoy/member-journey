<?php

namespace MemberJourney\Pub\Controller;

use XF\Mvc\ParameterBag;
use XF\Pub\Controller\AbstractController;

class Journey extends AbstractController
{
	protected function preDispatchController($action, ParameterBag $params)
	{
		$this->assertRegistrationRequired();

		if (!\XF::visitor()->hasPermission('memberJourney', 'view'))
		{
			throw $this->exception($this->noPermission());
		}
	}

	public function actionIndex()
	{
		$visitor = \XF::visitor();
		$repo = $this->getJourneyRepo();

		$journey = $repo->getOpenJourney($visitor) ?: $repo->getLatestJourney($visitor);
		if (!$journey || !$journey->List)
		{
			return $this->view('MemberJourney:Journey\None', 'mj_journey_none');
		}

		$data = $repo->evaluateJourney($journey);

		$filter = $this->filter('show', 'str');
		if (!in_array($filter, ['todo', 'done'], true))
		{
			$filter = 'all';
		}

		$entries = $data['entries'];
		if ($filter === 'todo')
		{
			$entries = array_filter($entries, function ($e) { return $e['state'] === 'todo'; });
		}
		else if ($filter === 'done')
		{
			$entries = array_filter($entries, function ($e) { return $e['state'] !== 'todo'; });
		}

		return $this->view('MemberJourney:Journey\View', 'mj_journey_view', [
			'journey' => $journey,
			'list' => $journey->List,
			'data' => $data,
			'entries' => $entries,
			'filter' => $filter,
			'isOpen' => $journey->isOpen(),
		]);
	}

	/**
	 * Action button of a "completes when the member follows the button" step: tick it, then go.
	 */
	public function actionGo()
	{
		list($journey, $step) = $this->assertOwnStep();

		if ($step->isClickStep() && $journey->isOpen())
		{
			$this->getJourneyRepo()->setStepState($journey, $step, 'done');
			$this->getJourneyRepo()->evaluateJourney($journey);
		}

		return $this->redirect($step->button_link ?: $this->buildLink('journey'));
	}

	public function actionSkip()
	{
		list($journey, $step) = $this->assertOwnStep();
		$repo = $this->getJourneyRepo();

		if ($step->can_skip && $journey->isOpen() && $repo->getStepState($journey, $step) === 'todo')
		{
			$repo->setStepState($journey, $step, 'skipped');
			$repo->evaluateJourney($journey);
		}

		return $this->redirect($this->getReturnLink());
	}

	public function actionUnskip()
	{
		list($journey, $step) = $this->assertOwnStep();
		$repo = $this->getJourneyRepo();

		if ($journey->isOpen() && $repo->getStepState($journey, $step) === 'skipped')
		{
			$repo->setStepState($journey, $step, null);
			$repo->evaluateJourney($journey);
		}

		return $this->redirect($this->getReturnLink());
	}

	public function actionDismiss()
	{
		$visitor = \XF::visitor();
		$repo = $this->getJourneyRepo();
		$journey = $repo->getOpenJourney($visitor);

		if (!$journey)
		{
			return $this->redirect($this->buildLink('index'));
		}

		if ($this->isPost())
		{
			$journey->dismissed = true;
			$journey->save();
			$repo->updateUserCache($visitor, null, null);

			return $this->redirect($this->buildLink('index'), \XF::phrase('mj_list_hidden'));
		}

		return $this->view('MemberJourney:Journey\Dismiss', 'mj_journey_dismiss', [
			'journey' => $journey,
			'list' => $journey->List,
		]);
	}

	/**
	 * @return array [UserJourney, Step]
	 */
	protected function assertOwnStep()
	{
		$this->assertValidCsrfToken($this->filter('t', 'str'));

		$journey = $this->getJourneyRepo()->getOpenJourney(\XF::visitor());
		if (!$journey)
		{
			throw $this->exception($this->redirect($this->buildLink('journey')));
		}

		/** @var \MemberJourney\Entity\Step $step */
		$step = $this->em()->find('MemberJourney:Step', $this->filter('step_id', 'uint'));
		if (!$step || $step->list_id !== $journey->list_id || !$step->active)
		{
			throw $this->exception($this->notFound(\XF::phrase('mj_requested_step_not_found')));
		}

		return [$journey, $step];
	}

	protected function getReturnLink()
	{
		$show = $this->filter('show', 'str');
		return $this->buildLink('journey', null, in_array($show, ['todo', 'done'], true) ? ['show' => $show] : []);
	}

	public static function getActivityDetails(array $activities)
	{
		return \XF::phrase('mj_viewing_their_journey');
	}

	/**
	 * @return \MemberJourney\Repository\Journey
	 */
	protected function getJourneyRepo()
	{
		return $this->repository('MemberJourney:Journey');
	}
}
