<?php

namespace MemberJourney;

use XF\Mvc\Entity\Entity;
use XF\Mvc\Entity\Manager;
use XF\Mvc\Entity\Structure;

class Listener
{
	/**
	 * entity_structure, hint XF\Entity\User
	 */
	public static function userEntityStructure(Manager $em, Structure &$structure)
	{
		$structure->columns['mj_last_seen'] = ['type' => Entity::UINT, 'default' => 0, 'changeLog' => false];
		$structure->columns['mj_journey_cache'] = [
			'type' => Entity::JSON_ARRAY,
			'nullable' => true,
			'default' => null,
			'changeLog' => false,
		];
	}

	/**
	 * controller_pre_dispatch: once an hour per member, check whether a journey should start
	 * (new member, or back after a long time away) and refresh their progress.
	 */
	public static function controllerPreDispatch(\XF\Mvc\Controller $controller, $action, \XF\Mvc\ParameterBag $params)
	{
		if (!($controller instanceof \XF\Pub\Controller\AbstractController))
		{
			return;
		}

		$visitor = \XF::visitor();
		if (!$visitor->user_id || $visitor->is_banned || $visitor->user_state !== 'valid')
		{
			return;
		}

		$lastSeen = intval($visitor->mj_last_seen);
		if ($lastSeen > \XF::$time - 3600)
		{
			return;
		}

		// Before the add-on knew this member, fall back to XenForo's own last activity.
		$previous = $lastSeen ?: intval($visitor->last_activity);

		try
		{
			\XF::db()->update('xf_user', ['mj_last_seen' => \XF::$time], 'user_id = ?', $visitor->user_id);
			$visitor->setAsSaved('mj_last_seen', \XF::$time);

			/** @var \MemberJourney\Repository\Journey $repo */
			$repo = \XF::repository('MemberJourney:Journey');
			$repo->checkVisit($visitor, $previous);

			/** @var \MemberJourney\Repository\Lapsed $lapsedRepo */
			$lapsedRepo = \XF::repository('MemberJourney:Lapsed');
			$lapsedRepo->checkVisit($visitor);
		}
		catch (\Exception $e)
		{
			\XF::logException($e, false, 'Member journey: ');
		}
	}
}
