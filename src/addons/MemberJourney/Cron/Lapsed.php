<?php

namespace MemberJourney\Cron;

class Lapsed
{
	/**
	 * Hourly: anniversary alerts (once a day) and a batch of "we miss you" emails.
	 */
	public static function run()
	{
		/** @var \MemberJourney\Repository\Lapsed $repo */
		$repo = \XF::repository('MemberJourney:Lapsed');
		$repo->sendAnniversaryAlerts();
		$repo->sendMissYouEmails();
	}
}
