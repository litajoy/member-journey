<?php

namespace MemberJourney\Entity;

use XF\Mvc\Entity\Entity;
use XF\Mvc\Entity\Structure;

/**
 * COLUMNS
 * @property int|null $journey_id
 * @property int $user_id
 * @property string $list_id
 * @property int $start_date
 * @property int $complete_date
 * @property bool $dismissed
 * @property int $xp
 * @property int $award_id
 *
 * RELATIONS
 * @property \XF\Entity\User $User
 * @property \MemberJourney\Entity\JourneyList $List
 */
class UserJourney extends Entity
{
	public function isComplete()
	{
		return $this->complete_date > 0;
	}

	public function getEndDate()
	{
		$list = $this->List;
		if (!$list || !$list->offer_days)
		{
			return 0;
		}
		return $this->start_date + $list->offer_days * 86400;
	}

	/**
	 * Still in progress and offered to the member.
	 */
	public function isOpen()
	{
		if ($this->isComplete() || $this->dismissed || !$this->List || !$this->List->active)
		{
			return false;
		}
		$end = $this->getEndDate();
		return !$end || $end > \XF::$time;
	}

	public function canView(&$error = null)
	{
		return $this->user_id && $this->user_id == \XF::visitor()->user_id;
	}

	protected function _postDelete()
	{
		$this->db()->delete('xf_mj_user_step', 'journey_id = ?', $this->journey_id);
	}

	public static function getStructure(Structure $structure)
	{
		$structure->table = 'xf_mj_user_journey';
		$structure->shortName = 'MemberJourney:UserJourney';
		$structure->primaryKey = 'journey_id';
		$structure->contentType = 'mj_journey';
		$structure->columns = [
			'journey_id' => ['type' => self::UINT, 'autoIncrement' => true, 'nullable' => true],
			'user_id' => ['type' => self::UINT, 'required' => true],
			'list_id' => ['type' => self::STR, 'maxLength' => 25, 'required' => true],
			'start_date' => ['type' => self::UINT, 'default' => \XF::$time],
			'complete_date' => ['type' => self::UINT, 'default' => 0],
			'dismissed' => ['type' => self::BOOL, 'default' => false],
			'xp' => ['type' => self::UINT, 'default' => 0],
			'award_id' => ['type' => self::UINT, 'default' => 0],
		];
		$structure->relations = [
			'User' => [
				'entity' => 'XF:User',
				'type' => self::TO_ONE,
				'conditions' => 'user_id',
				'primary' => true,
			],
			'List' => [
				'entity' => 'MemberJourney:JourneyList',
				'type' => self::TO_ONE,
				'conditions' => 'list_id',
				'primary' => true,
			],
		];

		return $structure;
	}
}
