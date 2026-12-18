<?php

namespace MemberJourney\Entity;

use XF\Mvc\Entity\Entity;
use XF\Mvc\Entity\Structure;

/**
 * COLUMNS
 * @property string $list_id 'new' or 'return'
 * @property string $title
 * @property string $description
 * @property bool $active
 * @property int $offer_days
 * @property int $inactive_days
 * @property int $award_id
 * @property string $progress_text
 * @property string $complete_message
 *
 * RELATIONS
 * @property \XF\Mvc\Entity\AbstractCollection|\MemberJourney\Entity\Step[] $Steps
 */
class JourneyList extends Entity
{
	public function isReturnList()
	{
		return $this->list_id === 'return';
	}

	/**
	 * Steps that count things (threads, replies...) only count activity after the journey started on the
	 * welcome back list; on the new member list everything since registration counts.
	 */
	public function countsFromStart()
	{
		return $this->isReturnList();
	}

	public static function getStructure(Structure $structure)
	{
		$structure->table = 'xf_mj_list';
		$structure->shortName = 'MemberJourney:JourneyList';
		$structure->primaryKey = 'list_id';
		$structure->columns = [
			'list_id' => ['type' => self::STR, 'maxLength' => 25, 'required' => true],
			'title' => ['type' => self::STR, 'maxLength' => 150, 'required' => 'please_enter_valid_title'],
			'description' => ['type' => self::STR, 'default' => ''],
			'active' => ['type' => self::BOOL, 'default' => true],
			'offer_days' => ['type' => self::UINT, 'default' => 30],
			'inactive_days' => ['type' => self::UINT, 'default' => 60],
			'award_id' => ['type' => self::UINT, 'default' => 0],
			'progress_text' => ['type' => self::STR, 'maxLength' => 250, 'default' => ''],
			'complete_message' => ['type' => self::STR, 'default' => ''],
		];
		$structure->relations = [
			'Steps' => [
				'entity' => 'MemberJourney:Step',
				'type' => self::TO_MANY,
				'conditions' => 'list_id',
				'order' => 'display_order',
			],
		];

		return $structure;
	}
}
