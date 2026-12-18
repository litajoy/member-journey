<?php

namespace MemberJourney\Repository;

use MemberJourney\Entity\JourneyList;
use MemberJourney\Entity\Step;
use MemberJourney\Entity\UserJourney;
use XF\Entity\User;
use XF\Mvc\Entity\Repository;

class Journey extends Repository
{
	/**
	 * How a step can complete. has_target = the admin sets how many are needed.
	 */
	public function getCriteria()
	{
		return [
			'join' => ['has_target' => false, 'icon' => 'fa-door-open'],
			'click' => ['has_target' => false, 'icon' => 'fa-hand-pointer'],
			'avatar' => ['has_target' => false, 'icon' => 'fa-user-circle'],
			'about' => ['has_target' => false, 'icon' => 'fa-id-card'],
			'signature' => ['has_target' => false, 'icon' => 'fa-signature'],
			'threads' => ['has_target' => true, 'icon' => 'fa-comment-alt'],
			'replies' => ['has_target' => true, 'icon' => 'fa-comments'],
			'reactions_given' => ['has_target' => true, 'icon' => 'fa-thumbs-up'],
			'reactions_received' => ['has_target' => true, 'icon' => 'fa-heart'],
			'follow' => ['has_target' => true, 'icon' => 'fa-user-plus'],
			'profile_posts' => ['has_target' => true, 'icon' => 'fa-comment-dots'],
		];
	}

	/**
	 * @return \XF\Mvc\Entity\AbstractCollection|JourneyList[]
	 */
	public function getLists()
	{
		return $this->finder('MemberJourney:JourneyList')->order('list_id')->fetch();
	}

	/**
	 * @return \XF\Mvc\Entity\Finder
	 */
	public function findStepsForList($listId, $activeOnly = true)
	{
		$finder = $this->finder('MemberJourney:Step')
			->where('list_id', $listId)
			->order(['display_order', 'step_id']);
		if ($activeOnly)
		{
			$finder->where('active', 1);
		}
		return $finder;
	}

	/**
	 * The journey the member is working through right now. A welcome back list wins over the new member list.
	 *
	 * @return UserJourney|null
	 */
	public function getOpenJourney(User $user)
	{
		if (!$user->user_id)
		{
			return null;
		}

		$journeys = $this->finder('MemberJourney:UserJourney')
			->with('List')
			->where('user_id', $user->user_id)
			->where('complete_date', 0)
			->where('dismissed', 0)
			->order('start_date', 'DESC')
			->fetch();

		/** @var UserJourney $journey */
		foreach ($journeys AS $journey)
		{
			if ($journey->isOpen())
			{
				return $journey;
			}
		}
		return null;
	}

	/**
	 * @return UserJourney|null
	 */
	public function getLatestJourney(User $user)
	{
		return $this->finder('MemberJourney:UserJourney')
			->with('List')
			->where('user_id', $user->user_id)
			->order('start_date', 'DESC')
			->fetchOne();
	}

	/**
	 * Starts a fresh journey on a list. Any open journey on the same list is closed first.
	 *
	 * @return UserJourney
	 */
	public function startJourney(User $user, $listId)
	{
		$this->db()->update('xf_mj_user_journey', ['dismissed' => 1],
			'user_id = ? AND list_id = ? AND complete_date = 0', [$user->user_id, $listId]);

		/** @var UserJourney $journey */
		$journey = $this->em->create('MemberJourney:UserJourney');
		$journey->user_id = $user->user_id;
		$journey->list_id = $listId;
		$journey->start_date = \XF::$time;
		$journey->save();

		return $journey;
	}

	/**
	 * Runs at most once an hour per member, on a front-end page view. Starts the new member list for recent
	 * sign-ups and the welcome back list for members who were away long enough.
	 *
	 * @param int $previousVisit when the member was last seen before this visit
	 */
	public function checkVisit(User $user, $previousVisit)
	{
		if (!$user->user_id || !$user->hasPermission('memberJourney', 'view'))
		{
			return;
		}

		$lists = $this->getLists();
		$started = false;

		/** @var JourneyList $return */
		$return = $lists['return'] ?? null;
		if ($return && $return->active && $return->inactive_days && $previousVisit
			&& $previousVisit < \XF::$time - $return->inactive_days * 86400
			&& $user->register_date < $previousVisit
		)
		{
			$this->startJourney($user, 'return');
			$started = true;
		}

		/** @var JourneyList $new */
		$new = $lists['new'] ?? null;
		if (!$started && $new && $new->active
			&& (!$new->offer_days || $user->register_date >= \XF::$time - $new->offer_days * 86400)
		)
		{
			$hadNew = $this->db()->fetchOne(
				'SELECT journey_id FROM xf_mj_user_journey WHERE user_id = ? AND list_id = ? LIMIT 1',
				[$user->user_id, 'new']
			);
			if (!$hadNew)
			{
				$this->startJourney($user, 'new');
				$started = true;
			}
		}

		$journey = $this->getOpenJourney($user);
		if ($journey)
		{
			$this->evaluateJourney($journey);
		}
		else if ($user->mj_journey_cache && !empty($user->mj_journey_cache['open']))
		{
			// The journey ran out of time or the list was switched off.
			$this->updateUserCache($user, null, null);
		}
	}

	/**
	 * Checks each step that is not done yet, records the ones the member has now completed, completes the
	 * journey when nothing is left, and returns everything the page and widget need.
	 */
	public function evaluateJourney(UserJourney $journey, $allowComplete = true)
	{
		$user = $journey->User;
		$list = $journey->List;
		if (!$user || !$list)
		{
			return null;
		}

		$steps = $this->findStepsForList($list->list_id)->fetch();
		$states = $this->db()->fetchAllKeyed(
			'SELECT * FROM xf_mj_user_step WHERE journey_id = ?', 'step_id', $journey->journey_id
		);

		$since = $list->countsFromStart() ? $journey->start_date : 0;
		$canChange = $journey->isOpen();

		$entries = [];
		$done = 0;
		$resolved = 0;
		$skipped = 0;
		$xp = 0;
		$xpTotal = 0;
		$nextId = null;

		/** @var Step $step */
		foreach ($steps AS $stepId => $step)
		{
			$state = isset($states[$stepId]) ? $states[$stepId]['state'] : 'todo';
			$date = isset($states[$stepId]) ? $states[$stepId]['state_date'] : 0;
			$goal = $step->goal;
			$progress = $state === 'done' ? $goal : 0;

			if ($state !== 'done' && $canChange)
			{
				$progress = min($goal, $this->getStepProgress($step, $user, $since));
				if ($progress >= $goal)
				{
					$state = 'done';
					$date = \XF::$time;
					$this->db()->insert('xf_mj_user_step', [
						'journey_id' => $journey->journey_id,
						'step_id' => $stepId,
						'state' => 'done',
						'state_date' => $date,
					], false, 'state = VALUES(state), state_date = VALUES(state_date)');
				}
			}

			$xpTotal += $step->xp;
			if ($state === 'done')
			{
				$done++;
				$resolved++;
				$xp += $step->xp;
			}
			else if ($state === 'skipped')
			{
				$skipped++;
				$resolved++;
			}
			else if ($nextId === null)
			{
				$nextId = $stepId;
			}

			$entries[$stepId] = [
				'step' => $step,
				'state' => $state,
				'date' => $date,
				'progress' => $progress,
				'goal' => $goal,
				'percent' => $goal ? floor($progress * 100 / $goal) : 0,
			];
		}

		$total = count($entries);
		$data = [
			'journey' => $journey,
			'list' => $list,
			'entries' => $entries,
			'total' => $total,
			'done' => $done,
			'skipped' => $skipped,
			'todo' => $total - $resolved,
			'resolved' => $resolved,
			'percent' => $total ? floor($done * 100 / $total) : 0,
			'xp' => $xp,
			'xpTotal' => $xpTotal,
			'nextId' => $nextId,
			'next' => $nextId ? $entries[$nextId]['step'] : null,
		];
		$data['progressText'] = $this->getProgressText($list, $done, $total);

		if ($journey->xp != $xp && !$journey->isComplete())
		{
			$journey->xp = $xp;
			$journey->saveIfChanged();
		}

		if ($allowComplete && $canChange && $total && $resolved >= $total)
		{
			$this->completeJourney($journey, $skipped == 0);
		}

		$this->updateUserCache($user, $journey, $data);

		return $data;
	}

	/**
	 * The list's editable progress line. {done}, {total} and {ordinal} ("первая", "first"...) are replaced.
	 */
	public function getProgressText(JourneyList $list, $done, $total)
	{
		$text = trim($list->progress_text);
		if ($text === '')
		{
			return \XF::phrase('mj_x_of_y_steps_completed', ['done' => $done, 'total' => $total])->render('raw');
		}
		if ($done < 1 && strpos($text, '{ordinal}') !== false)
		{
			return \XF::phrase('mj_progress_not_started', ['total' => $total])->render('raw');
		}

		$ordinal = $done <= 10
			? \XF::phrase('mj_ordinal_' . $done)->render('raw')
			: \XF::language()->numberFormat($done);

		return strtr($text, [
			'{done}' => $done,
			'{total}' => $total,
			'{ordinal}' => $ordinal,
		]);
	}

	/**
	 * @return int how far the member is towards the step's goal
	 */
	public function getStepProgress(Step $step, User $user, $since)
	{
		$db = $this->db();
		$userId = $user->user_id;
		$limit = $step->goal;
		$since = intval($since);

		switch ($step->criterion)
		{
			case 'join':
				return 1;

			case 'click':
				return 0;

			case 'avatar':
				return ($user->avatar_date || $user->gravatar) ? 1 : 0;

			case 'about':
				$profile = $user->Profile;
				if (!$profile)
				{
					return 0;
				}
				if (trim($profile->location) !== '' || trim($profile->website) !== '' || trim($profile->about) !== '')
				{
					return 1;
				}
				foreach ((array)$profile->getValue('custom_fields') AS $value)
				{
					if (is_array($value) ? array_filter($value, 'strlen') : trim(strval($value)) !== '')
					{
						return 1;
					}
				}
				return 0;

			case 'signature':
				return ($user->Profile && trim($user->Profile->signature) !== '') ? 1 : 0;

			case 'threads':
				return $this->countLimited(
					"SELECT thread_id FROM xf_thread WHERE user_id = ? AND discussion_state = 'visible' AND post_date >= ?",
					[$userId, $since], $limit
				);

			case 'replies':
				// Replies in different threads, so five replies in one thread count once.
				return $this->countLimited(
					"SELECT DISTINCT thread_id FROM xf_post WHERE user_id = ? AND position > 0 AND message_state = 'visible' AND post_date >= ?",
					[$userId, $since], $limit
				);

			case 'reactions_given':
				return $this->countLimited(
					'SELECT reaction_content_id FROM xf_reaction_content WHERE reaction_user_id = ? AND reaction_date >= ?',
					[$userId, $since], $limit
				);

			case 'reactions_received':
				return $this->countLimited(
					'SELECT reaction_content_id FROM xf_reaction_content WHERE content_user_id = ? AND is_counted = 1 AND reaction_date >= ?',
					[$userId, $since], $limit
				);

			case 'follow':
				return $this->countLimited(
					'SELECT follow_user_id FROM xf_user_follow WHERE user_id = ? AND follow_date >= ?',
					[$userId, $since], $limit
				);

			case 'profile_posts':
				return $this->countLimited(
					"SELECT profile_post_id FROM xf_profile_post WHERE user_id = ? AND message_state = 'visible' AND post_date >= ?",
					[$userId, $since], $limit
				);
		}

		return 0;
	}

	protected function countLimited($sql, array $params, $limit)
	{
		$limit = max(1, intval($limit));
		return intval($this->db()->fetchOne("SELECT COUNT(*) FROM ($sql LIMIT $limit) AS mj_count", $params));
	}

	public function setStepState(UserJourney $journey, Step $step, $state)
	{
		if ($state === null)
		{
			$this->db()->delete('xf_mj_user_step', 'journey_id = ? AND step_id = ?', [$journey->journey_id, $step->step_id]);
			return;
		}

		$this->db()->insert('xf_mj_user_step', [
			'journey_id' => $journey->journey_id,
			'step_id' => $step->step_id,
			'state' => $state,
			'state_date' => \XF::$time,
		], false, 'state = VALUES(state), state_date = VALUES(state_date)');
	}

	public function getStepState(UserJourney $journey, Step $step)
	{
		return $this->db()->fetchOne(
			'SELECT state FROM xf_mj_user_step WHERE journey_id = ? AND step_id = ?',
			[$journey->journey_id, $step->step_id]
		) ?: 'todo';
	}

	/**
	 * @param bool $allDone every step done, none skipped: only then is the list's award granted
	 */
	public function completeJourney(UserJourney $journey, $allDone)
	{
		$journey->complete_date = \XF::$time;

		$awardTitle = '';
		if ($allDone)
		{
			$awardTitle = $this->grantAward($journey);
		}
		$journey->save();

		$user = $journey->User;
		if ($user)
		{
			/** @var \XF\Repository\UserAlert $alertRepo */
			$alertRepo = $this->repository('XF:UserAlert');
			$alertRepo->alert($user, 0, '', 'mj_journey', $journey->journey_id, 'complete', [
				'title' => $journey->List ? $journey->List->title : '',
				'xp' => $journey->xp,
				'award_title' => $awardTitle,
			]);
		}
	}

	/**
	 * Optional Member Awards integration. Returns the award title when one was granted.
	 */
	protected function grantAward(UserJourney $journey)
	{
		$list = $journey->List;
		$user = $journey->User;
		if (!$list || !$list->award_id || !$user || !\XF::isAddOnActive('MemberAwards'))
		{
			return '';
		}

		$award = $this->em->find('MemberAwards:Award', $list->award_id);
		if (!$award || !$award->active)
		{
			return '';
		}

		// Do not hand out the same award twice while the first one is still held.
		$holds = $this->db()->fetchOne(
			'SELECT user_award_id FROM xf_ma_user_award WHERE user_id = ? AND award_id = ? AND is_active = 1
				AND (expiry_date = 0 OR expiry_date > ?) LIMIT 1',
			[$user->user_id, $award->award_id, \XF::$time]
		);
		if ($holds)
		{
			return '';
		}

		try
		{
			/** @var \MemberAwards\Service\UserAward\Granter $granter */
			$granter = \XF::service('MemberAwards:UserAward\Granter', $award, $user);
			$granter->setGrantedBy($this->repository('XF:User')->getGuestUser());
			$granter->setSource('journey');
			$granter->setReason($list->title);
			$granter->setSendAlert(false);
			if (!$granter->validate($errors))
			{
				return '';
			}
			$granter->save();
		}
		catch (\Exception $e)
		{
			\XF::logException($e, false, 'Member journey award: ');
			return '';
		}

		$journey->award_id = $award->award_id;
		return $award->title;
	}

	/**
	 * Keeps a small summary on the user record so the navigation tab and widget need no queries.
	 */
	public function updateUserCache(User $user, UserJourney $journey = null, array $data = null)
	{
		$cache = null;
		if ($journey && $data)
		{
			$cache = [
				'journey_id' => $journey->journey_id,
				'list_id' => $journey->list_id,
				'open' => $journey->isOpen(),
				'done' => $data['done'],
				'total' => $data['total'],
				'percent' => $data['percent'],
				'xp' => $data['xp'],
			];
		}

		if ($user->mj_journey_cache == $cache)
		{
			return;
		}

		$this->db()->update('xf_user', ['mj_journey_cache' => $cache === null ? null : json_encode($cache)],
			'user_id = ?', $user->user_id);
		$user->setAsSaved('mj_journey_cache', $cache);
	}

	/**
	 * Started / completed counts per list for the admin page.
	 */
	public function getListStats()
	{
		return $this->db()->fetchAllKeyed('
			SELECT list_id, COUNT(*) AS started, SUM(complete_date > 0) AS completed
			FROM xf_mj_user_journey
			GROUP BY list_id
		', 'list_id');
	}

	/**
	 * Default lists and steps, written in the board's default language when it is Russian.
	 */
	public function getDefaultContent($russian)
	{
		if ($russian)
		{
			return [
				'lists' => [
					'new' => ['title' => 'Ваш путь', 'description' => 'Несколько первых шагов, чтобы освоиться, познакомиться с людьми и стать своим.', 'offer_days' => 30, 'inactive_days' => 0,
						'progress_text' => 'Пройдена {ordinal} ступень из {total}',
						'complete_message' => 'Поздравляем! Вы прошли весь путь новичка и теперь вы — полноправная часть нашего сообщества. Спасибо, что вы с нами!'],
					'return' => ['title' => 'С возвращением', 'description' => 'Вы давно не заходили. Вот несколько шагов, чтобы снова влиться в общение.', 'offer_days' => 14, 'inactive_days' => 60,
						'progress_text' => 'Пройдена {ordinal} ступень из {total}',
						'complete_message' => 'Поздравляем! Вы снова в строю. Мы рады, что вы вернулись!'],
				],
				'lapsed' => [
					'mjNudgesTitle' => 'Продолжите с того места',
					'mjAnniversaryTitle' => 'Годовщина регистрации',
					'mjAnniversaryText' => 'Сегодня {years} г. с тех пор, как вы присоединились к {board}. Помните {link}?',
					'mjEmailTitle' => 'Мы скучаем по вам на {board}',
					'mjEmailText' => 'Мы не видели вас на {board} с {date}, а разговоры, в которых вы участвовали, продолжаются.',
					'mjBackAwardTitle' => 'Вернулся в строй',
				],
				'steps' => [
					['new', 'Добро пожаловать', 'Вы с нами. Этот шаг отмечается сам, как только вы зарегистрировались, так что никто не начинает с нуля.', 'join', 1, 10, '', '', false],
					['new', 'Покажите лицо', 'Загрузите аватар в настройках. На сообщения с аватаром отвечают охотнее.', 'avatar', 1, 25, 'Загрузить аватар', 'account/avatar', true],
					['new', 'Расскажите немного о себе', 'Укажите город или пару слов о себе в профиле. Достаточно одного поля.', 'about', 1, 25, 'Заполнить профиль', 'account/account-details', true],
					['new', 'Создайте первую тему', 'Начните своё обсуждение. Задайте вопрос или поделитесь опытом.', 'threads', 1, 50, 'Создать тему', 'forums/create-thread', true],
					['new', 'Ответьте в 5 темах', 'Присоединитесь к 5 обсуждениям в любых разделах. Короткие ответы тоже считаются, если они по делу.', 'replies', 5, 50, 'Найти тему для ответа', 'whats-new/posts', true],
					['new', 'Отреагируйте на 3 сообщения', 'Поставьте реакцию на 3 понравившихся сообщения. Это занимает секунду, а автору приятно.', 'reactions_given', 3, 25, 'Новые сообщения', 'whats-new/posts', true],
					['new', 'Подпишитесь на участника', 'Откройте профиль участника, которого интересно читать, и подпишитесь. Его новые темы появятся в вашей ленте.', 'follow', 1, 25, 'Найти участников', 'whats-new/posts', true],
					['return', 'С возвращением', 'Рады видеть вас снова. Этот шаг уже выполнен.', 'join', 1, 10, '', '', false],
					['return', 'Посмотрите, что нового', 'Загляните в свежие сообщения, чтобы узнать, что произошло, пока вас не было.', 'click', 1, 10, 'Что нового', 'whats-new', true],
					['return', 'Напишите ответ', 'Ответьте в любой теме. Простое «привет, я снова здесь» тоже подойдёт.', 'replies', 1, 25, 'Найти тему для ответа', 'whats-new/posts', true],
					['return', 'Отреагируйте на 3 сообщения', 'Отметьте реакцией 3 сообщения, которые вам понравились.', 'reactions_given', 3, 15, 'Новые сообщения', 'whats-new/posts', true],
					['return', 'Создайте тему', 'Расскажите, как у вас дела, или задайте вопрос, который накопился.', 'threads', 1, 50, 'Создать тему', 'forums/create-thread', true],
				],
			];
		}

		return [
			'lists' => [
				'new' => ['title' => 'Your journey', 'description' => 'A few first steps to settle in, meet people and become a familiar face around here.', 'offer_days' => 30, 'inactive_days' => 0,
					'progress_text' => '{done} of {total} steps completed',
					'complete_message' => 'Congratulations! You have finished the whole journey and you are now a real part of our community. Thank you for being here!'],
				'return' => ['title' => 'Welcome back', 'description' => 'It has been a while. Here are a few steps to get back into the conversation.', 'offer_days' => 14, 'inactive_days' => 60,
					'progress_text' => '{done} of {total} steps completed',
					'complete_message' => 'Congratulations! You are back in action. We are glad to have you back!'],
			],
			'lapsed' => [
				'mjNudgesTitle' => 'Pick up where you left off',
				'mjAnniversaryTitle' => 'Joining anniversary',
				'mjAnniversaryText' => 'You joined {board} {years} year(s) ago today. Remember {link}?',
				'mjEmailTitle' => 'We miss you at {board}',
				'mjEmailText' => 'We haven\'t seen you at {board} since {date}, and the conversations you were part of kept going.',
				'mjBackAwardTitle' => 'Back in action',
			],
			'steps' => [
				['new', 'Welcome aboard', 'You are in. This first step ticks itself the moment you join, so nobody starts the journey at zero.', 'join', 1, 10, '', '', false],
				['new', 'Put a face to your name', 'Upload an avatar from your account settings. Posts with a face get more replies.', 'avatar', 1, 25, 'Upload an avatar', 'account/avatar', true],
				['new', 'Tell us a little about you', 'Add a location or a line about yourself on your profile. One field is enough.', 'about', 1, 25, 'Edit your profile', 'account/account-details', true],
				['new', 'Start your first thread', 'Open a discussion of your own. Ask a question or share what you know.', 'threads', 1, 50, 'Start a thread', 'forums/create-thread', true],
				['new', 'Reply to 5 threads', 'Join 5 conversations in any forum. Short replies count, as long as they add something.', 'replies', 5, 50, 'Find a thread to reply to', 'whats-new/posts', true],
				['new', 'React to 3 posts', 'Leave a reaction on 3 posts you enjoyed. It takes a second and it tells the author somebody read them.', 'reactions_given', 3, 25, 'See new posts', 'whats-new/posts', true],
				['new', 'Follow a member', 'Open the profile of a member you like reading and follow them. Their new threads then show up in your news feed.', 'follow', 1, 25, 'Find members', 'whats-new/posts', true],
				['return', 'Welcome back', 'Good to see you again. This step is already done.', 'join', 1, 10, '', '', false],
				['return', 'Catch up on what\'s new', 'Have a look at the latest posts to see what happened while you were away.', 'click', 1, 10, 'See what\'s new', 'whats-new', true],
				['return', 'Say hello again', 'Reply in any thread. A simple "hi, I\'m back" is fine too.', 'replies', 1, 25, 'Find a thread to reply to', 'whats-new/posts', true],
				['return', 'React to 3 posts', 'Leave a reaction on 3 posts you enjoyed.', 'reactions_given', 3, 15, 'See new posts', 'whats-new/posts', true],
				['return', 'Start a thread', 'Tell everyone how you are doing, or ask that question you have been saving up.', 'threads', 1, 50, 'Start a thread', 'forums/create-thread', true],
			],
		];
	}
}
