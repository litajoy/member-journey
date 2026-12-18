<?php

namespace MemberJourney\Entity;

use XF\Mvc\Entity\Entity;
use XF\Mvc\Entity\Structure;

/**
 * COLUMNS
 * @property int|null $step_id
 * @property string $list_id
 * @property string $title
 * @property string $description
 * @property string $done_message
 * @property string $icon
 * @property int $xp
 * @property string $criterion
 * @property int $target
 * @property string $button_text
 * @property string $button_url
 * @property bool $can_skip
 * @property int $display_order
 * @property bool $active
 *
 * GETTERS
 * @property string|null $button_link
 * @property int $goal
 *
 * RELATIONS
 * @property \MemberJourney\Entity\JourneyList $List
 */
class Step extends Entity
{
	/**
	 * The full URL of the action button. Admins can enter a full URL, a path starting with /, or a forum route
	 * such as account/avatar.
	 */
	public function getButtonLink()
	{
		$url = trim($this->button_url);
		if ($url === '')
		{
			return null;
		}
		if (preg_match('#^(https?:)?//#i', $url) || $url[0] === '/')
		{
			return $url;
		}
		return \XF::app()->router('public')->buildLink($url);
	}

	/**
	 * How many of the thing the member needs (1 for yes/no steps).
	 */
	public function getGoal()
	{
		return $this->getCriterionInfo('has_target') ? max(1, $this->target) : 1;
	}

	public function isCountable()
	{
		return $this->getGoal() > 1;
	}

	public function isClickStep()
	{
		return $this->criterion === 'click';
	}

	public function getCriterionInfo($key = null)
	{
		$criteria = $this->getJourneyRepo()->getCriteria();
		$info = $criteria[$this->criterion] ?? ['has_target' => false, 'icon' => 'fa-check'];
		return $key ? ($info[$key] ?? null) : $info;
	}

	public function getIconName()
	{
		return $this->icon ?: $this->getCriterionInfo('icon');
	}

	protected function _preSave()
	{
		$criteria = $this->getJourneyRepo()->getCriteria();
		if (!isset($criteria[$this->criterion]))
		{
			$this->error(\XF::phrase('mj_please_choose_how_step_completes'), 'criterion');
		}
		if ($this->icon !== '' && !preg_match('/^[a-z0-9 \-]+$/i', $this->icon))
		{
			$this->error(\XF::phrase('mj_please_enter_valid_icon'), 'icon');
		}
	}

	protected function _postDelete()
	{
		$this->db()->delete('xf_mj_user_step', 'step_id = ?', $this->step_id);
	}

	public static function getStructure(Structure $structure)
	{
		$structure->table = 'xf_mj_step';
		$structure->shortName = 'MemberJourney:Step';
		$structure->primaryKey = 'step_id';
		$structure->columns = [
			'step_id' => ['type' => self::UINT, 'autoIncrement' => true, 'nullable' => true],
			'list_id' => ['type' => self::STR, 'maxLength' => 25, 'required' => true],
			'title' => ['type' => self::STR, 'maxLength' => 150, 'required' => 'please_enter_valid_title'],
			'description' => ['type' => self::STR, 'default' => ''],
			'done_message' => ['type' => self::STR, 'default' => ''],
			'icon' => ['type' => self::STR, 'maxLength' => 100, 'default' => ''],
			'xp' => ['type' => self::UINT, 'default' => 0],
			'criterion' => ['type' => self::STR, 'maxLength' => 50, 'required' => true],
			'target' => ['type' => self::UINT, 'default' => 1],
			'button_text' => ['type' => self::STR, 'maxLength' => 100, 'default' => ''],
			'button_url' => ['type' => self::STR, 'maxLength' => 250, 'default' => ''],
			'can_skip' => ['type' => self::BOOL, 'default' => true],
			'display_order' => ['type' => self::UINT, 'default' => 10],
			'active' => ['type' => self::BOOL, 'default' => true],
		];
		$structure->getters = [
			'button_link' => true,
			'goal' => true,
		];
		$structure->relations = [
			'List' => [
				'entity' => 'MemberJourney:JourneyList',
				'type' => self::TO_ONE,
				'conditions' => 'list_id',
				'primary' => true,
			],
		];

		return $structure;
	}

	/**
	 * @return \MemberJourney\Repository\Journey
	 */
	protected function getJourneyRepo()
	{
		return $this->repository('MemberJourney:Journey');
	}
}
