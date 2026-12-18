<?php

namespace MemberJourney\Option;

use XF\Option\AbstractOption;

class Award extends AbstractOption
{
	/**
	 * Select box of Member Awards awards, or a note when that add-on is not active.
	 */
	public static function renderSelect(\XF\Entity\Option $option, array $htmlParams)
	{
		$choices = [0 => \XF::phrase('mj_no_award')];
		if (\XF::isAddOnActive('MemberAwards'))
		{
			$rows = \XF::db()->fetchPairs('SELECT award_id, title FROM xf_ma_award ORDER BY display_order, award_id');
			foreach ($rows AS $id => $title)
			{
				$choices[$id] = $title;
			}
		}

		return static::getSelectRow($option, $htmlParams, $choices);
	}
}
