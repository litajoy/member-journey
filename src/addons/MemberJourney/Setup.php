<?php

namespace MemberJourney;

use XF\AddOn\AbstractSetup;
use XF\AddOn\StepRunnerInstallTrait;
use XF\AddOn\StepRunnerUninstallTrait;
use XF\AddOn\StepRunnerUpgradeTrait;
use XF\Db\Schema\Alter;
use XF\Db\Schema\Create;

class Setup extends AbstractSetup
{
	use StepRunnerInstallTrait;
	use StepRunnerUpgradeTrait;
	use StepRunnerUninstallTrait;

	// ################################ INSTALL ################################

	public function installStep1()
	{
		$sm = $this->schemaManager();

		if (!$sm->tableExists('xf_mj_list'))
		{
			$sm->createTable('xf_mj_list', function (Create $table)
			{
				$table->addColumn('list_id', 'varbinary', 25)->primaryKey();
				$table->addColumn('title', 'varchar', 150);
				$table->addColumn('description', 'text');
				$table->addColumn('active', 'tinyint', 3)->unsigned()->setDefault(1);
				// New member list: offered to members who joined within this many days, and stays open this long.
				// Welcome back list: stays open this many days after the member returns. 0 = until finished.
				$table->addColumn('offer_days', 'int')->unsigned()->setDefault(30);
				// Welcome back list: days away that count as inactive.
				$table->addColumn('inactive_days', 'int')->unsigned()->setDefault(60);
				// Member Awards award granted on completion (0 = none).
				$table->addColumn('award_id', 'int')->unsigned()->setDefault(0);
				$table->addColumn('progress_text', 'varchar', 250)->setDefault('');
				$table->addColumn('complete_message', 'text');
			});
		}

		if (!$sm->tableExists('xf_mj_step'))
		{
			$sm->createTable('xf_mj_step', function (Create $table)
			{
				$table->addColumn('step_id', 'int')->autoIncrement();
				$table->addColumn('list_id', 'varbinary', 25);
				$table->addColumn('title', 'varchar', 150);
				$table->addColumn('description', 'text');
				$table->addColumn('done_message', 'text');
				$table->addColumn('icon', 'varchar', 100)->setDefault('');
				$table->addColumn('xp', 'int')->unsigned()->setDefault(0);
				$table->addColumn('criterion', 'varbinary', 50);
				$table->addColumn('target', 'int')->unsigned()->setDefault(1);
				$table->addColumn('button_text', 'varchar', 100)->setDefault('');
				$table->addColumn('button_url', 'varchar', 250)->setDefault('');
				$table->addColumn('can_skip', 'tinyint', 3)->unsigned()->setDefault(1);
				$table->addColumn('display_order', 'int')->unsigned()->setDefault(10);
				$table->addColumn('active', 'tinyint', 3)->unsigned()->setDefault(1);
				$table->addKey(['list_id', 'display_order']);
			});
		}

		if (!$sm->tableExists('xf_mj_user_journey'))
		{
			$sm->createTable('xf_mj_user_journey', function (Create $table)
			{
				$table->addColumn('journey_id', 'int')->autoIncrement();
				$table->addColumn('user_id', 'int')->unsigned();
				$table->addColumn('list_id', 'varbinary', 25);
				$table->addColumn('start_date', 'int')->unsigned()->setDefault(0);
				$table->addColumn('complete_date', 'int')->unsigned()->setDefault(0);
				$table->addColumn('dismissed', 'tinyint', 3)->unsigned()->setDefault(0);
				$table->addColumn('xp', 'int')->unsigned()->setDefault(0);
				$table->addColumn('award_id', 'int')->unsigned()->setDefault(0);
				$table->addKey(['user_id', 'start_date']);
				$table->addKey(['list_id', 'complete_date']);
			});
		}

		if (!$sm->tableExists('xf_mj_user_step'))
		{
			$sm->createTable('xf_mj_user_step', function (Create $table)
			{
				$table->addColumn('journey_id', 'int')->unsigned();
				$table->addColumn('step_id', 'int')->unsigned();
				$table->addColumn('state', 'enum')->values(['done', 'skipped'])->setDefault('done');
				$table->addColumn('state_date', 'int')->unsigned()->setDefault(0);
				$table->addPrimaryKey(['journey_id', 'step_id']);
				$table->addKey('step_id');
			});
		}
	}

	public function installStep2()
	{
		$sm = $this->schemaManager();
		$sm->alterTable('xf_user', function (Alter $table) use ($sm)
		{
			if (!$sm->columnExists('xf_user', 'mj_last_seen'))
			{
				$table->addColumn('mj_last_seen', 'int')->unsigned()->setDefault(0);
			}
			if (!$sm->columnExists('xf_user', 'mj_journey_cache'))
			{
				$table->addColumn('mj_journey_cache', 'blob')->nullable();
			}
		});
	}

	public function installStep3()
	{
		$db = $this->db();
		if ($db->fetchOne('SELECT COUNT(*) FROM xf_mj_list'))
		{
			return;
		}

		$content = \XF::repository('MemberJourney:Journey')->getDefaultContent($this->isRussianBoard());

		foreach ($content['lists'] AS $listId => $list)
		{
			$db->insert('xf_mj_list', [
				'list_id' => $listId,
				'title' => $list['title'],
				'description' => $list['description'],
				'active' => 1,
				'offer_days' => $list['offer_days'],
				'inactive_days' => $list['inactive_days'],
				'award_id' => 0,
				'progress_text' => $list['progress_text'],
				'complete_message' => $list['complete_message'],
			]);
		}

		$order = [];
		foreach ($content['steps'] AS $step)
		{
			list($listId, $title, $description, $criterion, $target, $xp, $buttonText, $buttonUrl, $canSkip) = $step;
			$order[$listId] = ($order[$listId] ?? 0) + 10;
			$db->insert('xf_mj_step', [
				'list_id' => $listId,
				'title' => $title,
				'description' => $description,
				'done_message' => '',
				'icon' => '',
				'xp' => $xp,
				'criterion' => $criterion,
				'target' => $target,
				'button_text' => $buttonText,
				'button_url' => $buttonUrl,
				'can_skip' => $canSkip ? 1 : 0,
				'display_order' => $order[$listId],
				'active' => 1,
			]);
		}
	}

	public function installStep4()
	{
		$this->applyGlobalPermission('memberJourney', 'view', 'general', 'view');
	}

	public function installStep5()
	{
		$this->createMemberTable();
	}

	protected function isRussianBoard()
	{
		$db = $this->db();
		$languageId = intval(\XF::options()->defaultLanguageId);
		if (!$languageId)
		{
			return false;
		}
		$language = $db->fetchRow('SELECT language_code, title FROM xf_language WHERE language_id = ?', $languageId);
		if (!$language)
		{
			return false;
		}
		return stripos($language['language_code'], 'ru') === 0
			|| mb_stripos($language['title'], 'русск') !== false
			|| stripos($language['title'], 'russian') !== false;
	}

	/**
	 * Fills in member-facing texts that are still empty, in Russian on a Russian board.
	 */
	protected function seedTexts()
	{
		$repo = \XF::repository('MemberJourney:Journey');
		$content = $repo->getDefaultContent($this->isRussianBoard());
		$db = $this->db();

		foreach ($content['lists'] AS $listId => $list)
		{
			$db->update('xf_mj_list', ['progress_text' => $list['progress_text']], 'list_id = ? AND progress_text = ?', [$listId, '']);
			$db->update('xf_mj_list', ['complete_message' => $list['complete_message']], 'list_id = ? AND complete_message = ?', [$listId, '']);
		}

		// Read straight from the table: the options cache may predate this upgrade's new options.
		$current = $db->fetchPairs('SELECT option_id, option_value FROM xf_option WHERE option_id IN (' . $db->quote(array_keys($content['lapsed'])) . ')');
		$values = [];
		foreach ($content['lapsed'] AS $optionId => $text)
		{
			if (array_key_exists($optionId, $current) && trim(strval($current[$optionId])) === '')
			{
				$values[$optionId] = $text;
			}
		}
		if ($values)
		{
			\XF::repository('XF:Option')->updateOptions($values);
		}
	}

	/**
	 * Per-member state for the lapsed members tools.
	 */
	protected function createMemberTable()
	{
		$sm = $this->schemaManager();
		if ($sm->tableExists('xf_mj_member'))
		{
			return;
		}
		$sm->createTable('xf_mj_member', function (Create $table)
		{
			$table->addColumn('user_id', 'int')->unsigned()->primaryKey();
			$table->addColumn('last_post_date', 'int')->unsigned()->setDefault(0);
			// Set while the member is lapsed, cleared (with the comeback award) when they post again.
			$table->addColumn('was_lapsed', 'tinyint', 3)->unsigned()->setDefault(0);
			$table->addColumn('nudge_cache', 'blob')->nullable();
			$table->addColumn('nudge_date', 'int')->unsigned()->setDefault(0);
			$table->addColumn('email_count', 'int')->unsigned()->setDefault(0);
			$table->addColumn('email_date', 'int')->unsigned()->setDefault(0);
			$table->addColumn('email_opt_out', 'tinyint', 3)->unsigned()->setDefault(0);
			$table->addColumn('anniversary_year', 'smallint')->unsigned()->setDefault(0);
			$table->addKey('was_lapsed');
		});
	}

	protected function createWidgets()
	{
		foreach ([
			['mj_journey_forum_list', 'mj_journey', 5],
			['mj_lapsed_forum_list', 'mj_lapsed', 6],
		] AS list($key, $definition, $order))
		{
			if ($this->db()->fetchOne('SELECT widget_id FROM xf_widget WHERE widget_key = ?', $key))
			{
				continue;
			}
			try
			{
				$this->createWidget($key, $definition, ['positions' => ['forum_list_sidebar' => $order]]);
			}
			catch (\Exception $e)
			{
				// Already there, or the admin can add it by hand.
			}
		}
	}

	public function postInstall(array &$stateChanges)
	{
		$this->app->jobManager()->enqueueUnique('permissionRebuild', 'XF:PermissionRebuild', [], false);
		$this->createWidgets();
		$this->installTranslations();
		$this->seedTexts();
	}

	protected function installTranslations()
	{
		try
		{
			\MemberJourney\Translations\Installer::install();
		}
		catch (\Exception $e)
		{
			\XF::logException($e, false, 'Member Journey translations: ');
		}
	}

	// ################################ UPGRADE ################################

	// Future upgrade steps go here as upgradeVERSIONIDStepN().

	public function upgrade1000270Step1()
	{
		// "Find members" now opens the latest posts, where the members who are active right now are.
		$this->db()->update('xf_mj_step', ['button_url' => 'whats-new/posts'],
			'criterion = ? AND button_url = ?', ['follow', 'members']);
	}

	public function upgrade1010070Step1()
	{
		$this->createMemberTable();
	}

	public function upgrade1020070Step1()
	{
		$sm = $this->schemaManager();
		$sm->alterTable('xf_mj_list', function (Alter $table)
		{
			$table->addColumn('progress_text', 'varchar', 250)->setDefault('');
			$table->addColumn('complete_message', 'text');
		});
		$sm->alterTable('xf_mj_step', function (Alter $table)
		{
			$table->addColumn('done_message', 'text');
		});
	}

	public function postUpgrade($previousVersion, array &$stateChanges)
	{
		$this->seedTexts();
		if ($previousVersion < 1010070)
		{
			$this->createWidgets();
		}
		$this->installTranslations();
	}

	// ############################### UNINSTALL ###############################

	public function uninstallStep1()
	{
		$sm = $this->schemaManager();
		$sm->dropTable('xf_mj_list');
		$sm->dropTable('xf_mj_step');
		$sm->dropTable('xf_mj_user_journey');
		$sm->dropTable('xf_mj_user_step');
		$sm->dropTable('xf_mj_member');
	}

	public function uninstallStep2()
	{
		$this->schemaManager()->alterTable('xf_user', function (Alter $table)
		{
			$table->dropColumns(['mj_last_seen', 'mj_journey_cache']);
		});
	}

	public function uninstallStep3()
	{
		$db = $this->db();
		$db->delete('xf_permission_entry', 'permission_group_id = ?', 'memberJourney');
		$db->delete('xf_permission_entry_content', 'permission_group_id = ?', 'memberJourney');
		$db->delete('xf_user_alert', 'content_type = ?', 'mj_journey');
		$db->delete('xf_user_alert', 'content_type = ? AND action = ?', ['user', 'mj_anniversary']);
		$db->delete('xf_data_registry', 'data_key = ?', 'mjAnniversaryDay');
		$db->delete('xf_phrase', 'addon_id = ? AND language_id > 0', 'MemberJourney');

		foreach (['mj_journey_forum_list', 'mj_lapsed_forum_list'] AS $key)
		{
			try
			{
				$this->deleteWidget($key);
			}
			catch (\Exception $e)
			{
			}
		}
	}
}
