<?php

namespace MemberJourney\Translations;

/**
 * Adds this add-on's translated phrases to matching installed languages (e.g. every language whose
 * code starts with "ru"). Only this add-on's phrase titles are written; nothing else in the language
 * is touched, unlike a language XML import, which replaces the whole language.
 */
class Installer
{
	/**
	 * @return int number of phrases written
	 */
	public static function install()
	{
		$app = \XF::app();
		$em = $app->em();
		$written = 0;

		$addOn = json_decode(file_get_contents(dirname(__DIR__) . '/addon.json'), true);

		foreach (self::getTranslationFiles() AS $codePrefix => $file)
		{
			$phrases = require $file;
			if (!is_array($phrases) || !$phrases)
			{
				continue;
			}

			$titleHints = self::getTitleHints($codePrefix);
			$conditions = [['language_code', 'LIKE', $codePrefix . '%']];
			foreach ($titleHints AS $hint)
			{
				$conditions[] = ['title', 'LIKE', '%' . $hint . '%'];
			}
			$languages = $app->finder('XF:Language')->whereOr($conditions)->fetch();

			foreach ($languages AS $language)
			{
				foreach ($phrases AS $title => $text)
				{
					/** @var \XF\Entity\Phrase|null $phrase */
					$phrase = $em->findOne('XF:Phrase', [
						'language_id' => $language->language_id,
						'title' => $title,
					]);

					if ($phrase && $phrase->phrase_text === $text)
					{
						continue;
					}
					if (!$phrase)
					{
						$phrase = $em->create('XF:Phrase');
						$phrase->language_id = $language->language_id;
						$phrase->title = $title;
					}

					$phrase->phrase_text = $text;
					$phrase->addon_id = 'MemberJourney';
					$phrase->version_id = $addOn['version_id'] ?? 0;
					$phrase->version_string = $addOn['version_string'] ?? '';
					if ($phrase->save(false))
					{
						$written++;
					}
				}
			}
		}

		return $written;
	}

	protected static function getTitleHints($codePrefix)
	{
		$hints = [
			'ru' => ['Русск', 'Russian'],
		];
		return $hints[$codePrefix] ?? [];
	}

	/**
	 * @return array [language code prefix => file]
	 */
	protected static function getTranslationFiles()
	{
		$files = [];
		foreach (glob(__DIR__ . '/*.php') AS $file)
		{
			$code = basename($file, '.php');
			if (preg_match('/^[a-z]{2}$/', $code))
			{
				$files[$code] = $file;
			}
		}
		return $files;
	}
}
