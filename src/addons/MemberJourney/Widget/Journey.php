<?php

namespace MemberJourney\Widget;

use XF\Widget\AbstractWidget;

class Journey extends AbstractWidget
{
	public function render()
	{
		$visitor = \XF::visitor();
		if (!$visitor->user_id || !$visitor->hasPermission('memberJourney', 'view'))
		{
			return '';
		}

		$cache = $visitor->mj_journey_cache;
		if (!$cache || empty($cache['open']))
		{
			return '';
		}

		/** @var \MemberJourney\Repository\Journey $repo */
		$repo = $this->repository('MemberJourney:Journey');
		$journey = $repo->getOpenJourney($visitor);
		if (!$journey)
		{
			$repo->updateUserCache($visitor, null, null);
			return '';
		}

		$data = $repo->evaluateJourney($journey);
		if (!$data || !$data['total'] || !$journey->isOpen())
		{
			return '';
		}

		return $this->renderer('mj_widget_journey', [
			'data' => $data,
			'title' => $this->getTitle() ?: $data['list']->title,
		]);
	}

	public function getOptionsTemplate()
	{
		return null;
	}
}
