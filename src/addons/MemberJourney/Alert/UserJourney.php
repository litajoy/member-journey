<?php

namespace MemberJourney\Alert;

use XF\Alert\AbstractHandler;
use XF\Mvc\Entity\Entity;

class UserJourney extends AbstractHandler
{
	public function getEntityWith()
	{
		return ['List'];
	}

	public function canViewContent(Entity $entity, &$error = null)
	{
		/** @var \MemberJourney\Entity\UserJourney $entity */
		return $entity->canView($error);
	}

	public function getOptOutActions()
	{
		return ['complete'];
	}

	public function getOptOutDisplayOrder()
	{
		return 90100;
	}
}
