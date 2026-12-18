<?php

namespace MemberJourney\Widget;

use XF\Widget\AbstractWidget;

class Lapsed extends AbstractWidget
{
	public function render()
	{
		$visitor = \XF::visitor();
		if (!$visitor->user_id || !$visitor->message_count || !$visitor->hasPermission('memberJourney', 'view'))
		{
			return '';
		}

		/** @var \MemberJourney\Repository\Lapsed $repo */
		$repo = $this->repository('MemberJourney:Lapsed');
		$nudges = $repo->getNudgesForDisplay($visitor);
		if (!$nudges)
		{
			return '';
		}

		return $this->renderer('mj_widget_lapsed', [
			'nudges' => $nudges,
			'title' => $this->getTitle() ?: $repo->getNudgesTitle(),
		]);
	}

	public function getOptionsTemplate()
	{
		return null;
	}
}
