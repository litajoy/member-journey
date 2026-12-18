<?php

namespace MemberJourney\Repository;

use XF\Entity\User;
use XF\Mvc\Entity\Repository;

/**
 * Lapsed members: people who used to post and stopped. Three tools bring them back:
 * nudges on the forum home page (for those who still visit), joining anniversary alerts, and a capped
 * "we miss you" email (for those who no longer visit, only if they allow emails from the forum).
 */
class Lapsed extends Repository
{
	public function getMemberRow($userId)
	{
		return $this->db()->fetchRow('SELECT * FROM xf_mj_member WHERE user_id = ?', $userId) ?: null;
	}

	public function updateMemberRow($userId, array $values)
	{
		$values['user_id'] = $userId;
		$updates = [];
		foreach (array_keys($values) AS $col)
		{
			if ($col !== 'user_id')
			{
				$updates[] = "`$col` = VALUES(`$col`)";
			}
		}
		$this->db()->insert('xf_mj_member', $values, false, implode(', ', $updates));
	}

	public function isLapsed($messageCount, $lastPostDate)
	{
		$options = \XF::options();
		return $messageCount >= max(1, intval($options->mjLapsedMinPosts))
			&& $lastPostDate > 0
			&& $lastPostDate < \XF::$time - max(1, intval($options->mjLapsedDays)) * 86400;
	}

	/**
	 * Hourly, on a page view: work out whether the member has gone quiet, refresh their home page nudges,
	 * reset the email count now that they are back, and give the "back in action" award after a comeback post.
	 */
	public function checkVisit(User $user)
	{
		if (!$user->user_id || !$user->message_count)
		{
			return;
		}

		$options = \XF::options();
		$row = $this->getMemberRow($user->user_id);
		$lastPost = intval($this->db()->fetchOne(
			"SELECT MAX(post_date) FROM xf_post WHERE user_id = ? AND message_state = 'visible'", $user->user_id
		));

		$lapsed = $this->isLapsed($user->message_count, $lastPost);
		$wasLapsed = $row ? (bool)$row['was_lapsed'] : false;

		$values = [
			'last_post_date' => $lastPost,
			'email_count' => 0, // they are visiting again, so a future absence may be emailed again
			'nudge_cache' => null,
			'nudge_date' => \XF::$time,
		];

		if ($lapsed)
		{
			$values['was_lapsed'] = 1;
			if ($options->mjNudgesEnabled)
			{
				$values['nudge_cache'] = json_encode($this->buildNudges($user, $lastPost));
			}
		}
		else if ($wasLapsed && $lastPost > \XF::$time - 7 * 86400)
		{
			// Posted again after a long silence.
			$values['was_lapsed'] = 0;
			$this->grantBackAward($user);
		}

		$this->updateMemberRow($user->user_id, $values);
	}

	/**
	 * Ids only: permissions are checked again when the nudges are shown.
	 */
	public function buildNudges(User $user, $lastPost)
	{
		$db = $this->db();

		// Their own recent threads (started or replied in) that have new replies since they last posted there.
		$threadRows = $db->fetchAll("
			SELECT p.thread_id, MAX(p.post_date) AS my_last
			FROM (
				SELECT thread_id, post_date FROM xf_post
				WHERE user_id = ? AND message_state = 'visible'
				ORDER BY post_date DESC
				LIMIT 300
			) AS p
			GROUP BY p.thread_id
		", $user->user_id);

		$threads = [];
		if ($threadRows)
		{
			$myLast = [];
			foreach ($threadRows AS $r)
			{
				$myLast[$r['thread_id']] = intval($r['my_last']);
			}
			$active = $db->fetchAll("
				SELECT thread_id, last_post_date FROM xf_thread
				WHERE thread_id IN (" . $db->quote(array_keys($myLast)) . ")
					AND discussion_state = 'visible'
				ORDER BY last_post_date DESC
				LIMIT 30
			");
			foreach ($active AS $t)
			{
				$since = $myLast[$t['thread_id']] ?? 0;
				if ($t['last_post_date'] <= $since)
				{
					continue;
				}
				$new = intval($db->fetchOne("
					SELECT COUNT(*) FROM (
						SELECT post_id FROM xf_post
						WHERE thread_id = ? AND post_date > ? AND message_state = 'visible' AND user_id <> ?
						LIMIT 999
					) AS c
				", [$t['thread_id'], $since, $user->user_id]));
				if ($new)
				{
					$threads[] = [intval($t['thread_id']), $new];
				}
				if (count($threads) >= 6)
				{
					break;
				}
			}
		}

		// Forums they used to post in most, and the newest thread there since they went quiet.
		$forums = [];
		$nodeRows = $db->fetchAll("
			SELECT t.node_id, COUNT(*) AS posts
			FROM (
				SELECT thread_id FROM xf_post
				WHERE user_id = ? AND message_state = 'visible'
				ORDER BY post_date DESC
				LIMIT 300
			) AS p
			INNER JOIN xf_thread AS t ON (t.thread_id = p.thread_id)
			GROUP BY t.node_id
			ORDER BY posts DESC
			LIMIT 4
		", $user->user_id);
		foreach ($nodeRows AS $n)
		{
			$threadId = intval($db->fetchOne("
				SELECT thread_id FROM xf_thread
				WHERE node_id = ? AND discussion_state = 'visible' AND post_date > ? AND user_id <> ?
				ORDER BY post_date DESC
				LIMIT 1
			", [$n['node_id'], $lastPost, $user->user_id]));
			if ($threadId)
			{
				$forums[] = [intval($n['node_id']), $threadId];
			}
		}

		return ['threads' => $threads, 'forums' => $forums];
	}

	/**
	 * Nudges for the visitor, with entities loaded and permission checked. Null when there is nothing to show.
	 */
	public function getNudgesForDisplay(User $user)
	{
		if (!\XF::options()->mjNudgesEnabled)
		{
			return null;
		}
		$row = $this->getMemberRow($user->user_id);
		if (!$row || !$row['was_lapsed'] || !$row['nudge_cache'])
		{
			return null;
		}
		$cache = json_decode($row['nudge_cache'], true);
		if (!$cache)
		{
			return null;
		}

		$threadIds = [];
		foreach ($cache['threads'] ?? [] AS $t)
		{
			$threadIds[] = $t[0];
		}
		foreach ($cache['forums'] ?? [] AS $f)
		{
			$threadIds[] = $f[1];
		}
		if (!$threadIds)
		{
			return null;
		}

		$loaded = $this->finder('XF:Thread')
			->where('thread_id', array_unique($threadIds))
			->with(['Forum', 'Forum.Node', 'Forum.Node.Permissions|' . \XF::visitor()->permission_combination_id])
			->fetch();

		$threads = [];
		foreach ($cache['threads'] ?? [] AS $t)
		{
			$thread = $loaded[$t[0]] ?? null;
			if ($thread && $thread->canView())
			{
				$threads[] = ['thread' => $thread, 'new' => $t[1]];
			}
			if (count($threads) >= 3)
			{
				break;
			}
		}

		$forums = [];
		foreach ($cache['forums'] ?? [] AS $f)
		{
			$thread = $loaded[$f[1]] ?? null;
			if ($thread && $thread->canView() && $thread->Forum)
			{
				$forums[] = ['forum' => $thread->Forum, 'thread' => $thread];
			}
			if (count($forums) >= 2)
			{
				break;
			}
		}

		if (!$threads && !$forums)
		{
			return null;
		}

		return ['threads' => $threads, 'forums' => $forums];
	}

	protected function grantBackAward(User $user)
	{
		$awardId = intval(\XF::options()->mjBackAwardId);
		if (!$awardId || !\XF::isAddOnActive('MemberAwards'))
		{
			return;
		}

		$award = $this->em->find('MemberAwards:Award', $awardId);
		if (!$award || !$award->active)
		{
			return;
		}

		try
		{
			/** @var \MemberAwards\Service\UserAward\Granter $granter */
			$granter = \XF::service('MemberAwards:UserAward\Granter', $award, $user);
			$granter->setGrantedBy($this->repository('XF:User')->getGuestUser());
			$granter->setSource('comeback');
			$granter->setReason(trim(strval(\XF::options()->mjBackAwardTitle)) ?: \XF::phrase('mj_back_award_reason')->render('raw'));
			if ($granter->validate($errors))
			{
				$granter->save();
			}
		}
		catch (\Exception $e)
		{
			\XF::logException($e, false, 'Member journey back award: ');
		}
	}

	// ############################ ANNIVERSARIES ############################

	/**
	 * Once a day: alert members on the day they joined, one year or more ago.
	 */
	public function sendAnniversaryAlerts()
	{
		$options = \XF::options();
		if (!$options->mjAnniversaryEnabled)
		{
			return 0;
		}

		$today = gmdate('Y-m-d', \XF::$time);
		$registry = \XF::registry();
		if ($registry->get('mjAnniversaryDay') === $today)
		{
			return 0;
		}
		$registry->set('mjAnniversaryDay', $today);

		$monthDays = [gmdate('m-d', \XF::$time)];
		if (gmdate('m-d', \XF::$time) === '02-28' && !gmdate('L', \XF::$time))
		{
			$monthDays[] = '02-29';
		}

		$db = $this->db();
		$year = intval(gmdate('Y', \XF::$time));
		$rows = $db->fetchAll("
			SELECT u.user_id, u.register_date
			FROM xf_user AS u
			LEFT JOIN xf_mj_member AS m ON (m.user_id = u.user_id)
			WHERE DATE_FORMAT(FROM_UNIXTIME(u.register_date), '%m-%d') IN (" . $db->quote($monthDays) . ")
				AND u.register_date < ?
				AND u.user_state = 'valid' AND u.is_banned = 0
				AND u.message_count >= ?
				AND (m.anniversary_year IS NULL OR m.anniversary_year < ?)
		", [\XF::$time - 300 * 86400, intval($options->mjAnniversaryMinPosts), $year]);

		/** @var \XF\Repository\UserAlert $alertRepo */
		$alertRepo = $this->repository('XF:UserAlert');
		$sent = 0;

		foreach ($rows AS $row)
		{
			$years = $year - intval(gmdate('Y', $row['register_date']));
			if ($years < 1)
			{
				continue;
			}
			$this->updateMemberRow($row['user_id'], ['anniversary_year' => $year]);

			/** @var User $user */
			$user = $this->em->find('XF:User', $row['user_id']);
			if (!$user)
			{
				continue;
			}

			$firstPostId = intval($db->fetchOne("
				SELECT post_id FROM xf_post
				WHERE user_id = ? AND message_state = 'visible'
				ORDER BY post_date ASC
				LIMIT 1
			", $user->user_id));

			$alertRepo->alert($user, 0, '', 'user', $user->user_id, 'mj_anniversary', [
				'years' => $years,
				'first_post_id' => $firstPostId,
				'html' => $this->buildAnniversaryHtml($years, $firstPostId),
			]);
			$sent++;
		}

		return $sent;
	}

	/**
	 * The admin's anniversary text with {years}, {board} and {link} (to the first post) filled in.
	 */
	public function buildAnniversaryHtml($years, $firstPostId)
	{
		$text = trim(strval(\XF::options()->mjAnniversaryText));
		if ($text === '')
		{
			return '';
		}

		$html = htmlspecialchars(strtr($text, [
			'{years}' => $years,
			'{board}' => \XF::options()->boardTitle,
		]), ENT_QUOTES, 'UTF-8');

		if (strpos($html, '{link}') !== false)
		{
			$label = htmlspecialchars(\XF::phrase('mj_your_first_post')->render('raw'), ENT_QUOTES, 'UTF-8');
			$link = $firstPostId
				? '<a href="' . htmlspecialchars(\XF::app()->router('public')->buildLink('posts', ['post_id' => $firstPostId]), ENT_QUOTES, 'UTF-8')
					. '" class="fauxBlockLink-blockLink">' . $label . '</a>'
				: $label;
			$html = str_replace('{link}', $link, $html);
		}

		return $html;
	}

	public function getNudgesTitle()
	{
		return trim(strval(\XF::options()->mjNudgesTitle)) ?: \XF::phrase('mj_pick_up_where_you_left_off');
	}

	// ############################ WE MISS YOU EMAIL ############################

	/**
	 * Members who posted, stopped visiting, allow emails from the forum, have not opted out and have not
	 * reached the email cap for this absence.
	 */
	public function findEmailCandidates($limit)
	{
		$options = \XF::options();
		$now = \XF::$time;
		$maxAway = intval($options->mjEmailMaxAwayDays);
		$db = $this->db();

		return $db->fetchAllColumn("
			SELECT u.user_id
			FROM xf_user AS u
			INNER JOIN xf_user_option AS o ON (o.user_id = u.user_id)
			LEFT JOIN xf_mj_member AS m ON (m.user_id = u.user_id)
			WHERE u.message_count >= ?
				AND u.last_activity < ?
				" . ($maxAway ? 'AND u.last_activity > ' . intval($now - $maxAway * 86400) : '') . "
				AND u.user_state = 'valid' AND u.is_banned = 0
				AND u.email <> ''
				AND o.receive_admin_email = 1
				AND (m.email_opt_out IS NULL OR m.email_opt_out = 0)
				AND (m.email_count IS NULL OR m.email_count < ?)
				AND (m.email_date IS NULL OR m.email_date < ?)
			ORDER BY u.message_count DESC
			LIMIT " . max(1, intval($limit)) . "
		", [
			max(1, intval($options->mjLapsedMinPosts)),
			$now - max(1, intval($options->mjEmailAwayDays)) * 86400,
			max(1, intval($options->mjEmailMax)),
			$now - max(1, intval($options->mjEmailGapDays)) * 86400,
		]);
	}

	public function sendMissYouEmails()
	{
		$options = \XF::options();
		if (!$options->mjEmailEnabled)
		{
			return 0;
		}

		$sent = 0;
		foreach ($this->findEmailCandidates($options->mjEmailBatch) AS $userId)
		{
			/** @var User $user */
			$user = $this->em->find('XF:User', $userId, ['Option']);
			if (!$user || !$user->email)
			{
				continue;
			}

			$row = $this->getMemberRow($userId);
			$this->updateMemberRow($userId, [
				'email_count' => ($row ? intval($row['email_count']) : 0) + 1,
				'email_date' => \XF::$time,
			]);

			try
			{
				$this->sendMissYouEmail($user);
				$sent++;
			}
			catch (\Exception $e)
			{
				\XF::logException($e, false, 'Member journey email: ');
			}
		}

		return $sent;
	}

	public function sendMissYouEmail(User $user)
	{
		$db = $this->db();
		$since = intval($user->last_activity);

		$threads = \XF::asVisitor($user, function () use ($user, $since, $db)
		{
			// Their own recent threads that got replies while they were away.
			$threadIds = $db->fetchAllColumn("
				SELECT DISTINCT p.thread_id
				FROM (
					SELECT thread_id FROM xf_post
					WHERE user_id = ? AND message_state = 'visible'
					ORDER BY post_date DESC
					LIMIT 300
				) AS p
			", $user->user_id);
			if (!$threadIds)
			{
				return [];
			}

			$found = $this->finder('XF:Thread')
				->where('thread_id', $threadIds)
				->where('discussion_state', 'visible')
				->where('last_post_date', '>', $since)
				->with(['Forum', 'Forum.Node'])
				->order('last_post_date', 'DESC')
				->limit(15)
				->fetch();

			$out = [];
			foreach ($found AS $thread)
			{
				if (!$thread->canView())
				{
					continue;
				}
				$new = intval($db->fetchOne("
					SELECT COUNT(*) FROM (
						SELECT post_id FROM xf_post
						WHERE thread_id = ? AND post_date > ? AND message_state = 'visible' AND user_id <> ?
						LIMIT 999
					) AS c
				", [$thread->thread_id, $since, $user->user_id]));
				if ($new)
				{
					$out[] = ['thread' => $thread, 'new' => $new];
				}
				if (count($out) >= 5)
				{
					break;
				}
			}
			return $out;
		});

		$newThreads = intval($db->fetchOne(
			"SELECT COUNT(*) FROM xf_thread WHERE post_date > ? AND discussion_state = 'visible'", $since
		));

		$mail = \XF::app()->mailer()->newMail();
		$mail->setToUser($user);
		$options = \XF::options();
		$replace = [
			'{name}' => $user->username,
			'{board}' => $options->boardTitle,
			'{date}' => \XF::language()->date($since),
		];
		$subject = trim(strval($options->mjEmailTitle));
		$intro = trim(strval($options->mjEmailText));

		$mail->setTemplate('mj_we_miss_you', [
			'subject' => $subject !== '' ? strtr($subject, $replace) : '',
			'intro' => $intro !== '' ? strtr($intro, $replace) : '',
			'user' => $user,
			'threads' => $threads,
			'newThreads' => $newThreads,
			'since' => $since,
			'stopUrl' => $this->getStopEmailsUrl($user),
		]);
		$mail->queue();
	}

	public function getStopEmailsKey($userId, $email)
	{
		return substr(hash_hmac('sha256', $userId . '|' . strtolower($email), strval(\XF::config('globalSalt'))), 0, 32);
	}

	public function getStopEmailsUrl(User $user)
	{
		return \XF::app()->router('public')->buildLink('canonical:journey/stop-emails', null, [
			'u' => $user->user_id,
			'k' => $this->getStopEmailsKey($user->user_id, $user->email),
		]);
	}

	// ############################ ADMIN ############################

	public function getLapsedStats()
	{
		$options = \XF::options();
		$db = $this->db();
		$minPosts = max(1, intval($options->mjLapsedMinPosts));

		return [
			'away' => intval($db->fetchOne("
				SELECT COUNT(*) FROM xf_user
				WHERE message_count >= ? AND last_activity < ? AND user_state = 'valid' AND is_banned = 0
			", [$minPosts, \XF::$time - max(1, intval($options->mjEmailAwayDays)) * 86400])),
			'quiet' => intval($db->fetchOne('SELECT COUNT(*) FROM xf_mj_member WHERE was_lapsed = 1')),
			'emailed' => intval($db->fetchOne('SELECT COUNT(*) FROM xf_mj_member WHERE email_date > 0')),
			'optedOut' => intval($db->fetchOne('SELECT COUNT(*) FROM xf_mj_member WHERE email_opt_out = 1')),
		];
	}

	/**
	 * Members who used to post, most posts first: those who stopped visiting, and those who still visit
	 * but went quiet.
	 */
	public function getLapsedMembers($show, $page, $perPage, &$total = null)
	{
		$options = \XF::options();
		$db = $this->db();
		$minPosts = max(1, intval($options->mjLapsedMinPosts));
		$awayCut = \XF::$time - max(1, intval($options->mjEmailAwayDays)) * 86400;

		if ($show === 'quiet')
		{
			$where = 'm.was_lapsed = 1 AND u.last_activity >= ' . intval($awayCut);
		}
		else
		{
			$where = 'u.last_activity < ' . intval($awayCut);
		}

		$base = "
			FROM xf_user AS u
			LEFT JOIN xf_mj_member AS m ON (m.user_id = u.user_id)
			WHERE u.message_count >= ? AND u.user_state = 'valid' AND u.is_banned = 0 AND $where
		";

		$total = intval($db->fetchOne("SELECT COUNT(*) $base", $minPosts));

		$rows = $db->fetchAllKeyed("
			SELECT u.user_id, m.last_post_date, m.email_count, m.email_date, m.email_opt_out
			$base
			ORDER BY u.message_count DESC
			LIMIT " . intval(($page - 1) * $perPage) . ', ' . intval($perPage) . "
		", 'user_id', $minPosts);

		$users = $rows ? $this->em->findByIds('XF:User', array_keys($rows), ['Option']) : [];

		$out = [];
		foreach ($rows AS $userId => $row)
		{
			if (isset($users[$userId]))
			{
				$out[] = ['user' => $users[$userId], 'row' => $row];
			}
		}
		return $out;
	}
}
