<?php
/**
 * Generates src/addons/MemberJourney/_data/*.xml from dev/ sources and builds the release zip.
 * Usage: php dev/build.php [--zip]
 */

$root = dirname(__DIR__);
$addonDir = "$root/src/addons/MemberJourney";
$dataDir = "$addonDir/_data";
$addon = json_decode(file_get_contents("$addonDir/addon.json"), true);
$vid = $addon['version_id'];
$vstr = $addon['version_string'];

function cdata($s) { return '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $s) . ']]>'; }
function attr($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_XML1, 'UTF-8'); }
function writeXml($file, $xml)
{
	$dom = new DOMDocument();
	if (!$dom->loadXML($xml)) { fwrite(STDERR, "Invalid XML: $file\n"); exit(1); }
	file_put_contents($file, $xml);
}

if (!is_dir($dataDir)) mkdir($dataDir, 0777, true);
$head = '<?xml version="1.0" encoding="utf-8"?>' . "\n";

// phrases
$phrases = require __DIR__ . '/phrases.php';
ksort($phrases);
$x = $head . "<phrases>\n";
foreach ($phrases AS $title => $text)
{
	$x .= '  <phrase title="' . attr($title) . '" version_id="' . $vid . '" version_string="' . attr($vstr) . '">' . cdata($text) . "</phrase>\n";
}
writeXml("$dataDir/phrases.xml", $x . "</phrases>\n");

// templates
$x = $head . "<templates>\n";
foreach (['admin', 'public', 'email'] AS $type)
{
	$files = glob(__DIR__ . "/templates/$type/*");
	sort($files);
	foreach ($files AS $f)
	{
		$title = preg_replace('/\.html$/', '', basename($f));
		$x .= '  <template type="' . $type . '" title="' . attr($title) . '" version_id="' . $vid . '" version_string="' . attr($vstr) . '">' . cdata(rtrim(file_get_contents($f)) . "\n") . "</template>\n";
	}
}
writeXml("$dataDir/templates.xml", $x . "</templates>\n");

// static XML files are kept as-is in dev/data and copied
foreach (glob(__DIR__ . '/data/*.xml') AS $f)
{
	writeXml("$dataDir/" . basename($f), file_get_contents($f));
}

// Russian language pack (import via Appearance > Languages > Import, overwriting the Russian language)
$ru = require __DIR__ . '/phrases_ru.php';
if ($missing = array_diff_key($phrases, $ru)) { fwrite(STDERR, 'Missing Russian phrases: ' . implode(', ', array_keys($missing)) . "\n"); exit(1); }
ksort($ru);
$x = $head . '<language title="Русский" language_code="ru-RU" text_direction="LTR" export_version="2">' . "\n";
foreach ($ru AS $title => $text)
{
	$x .= '  <phrase title="' . attr($title) . '" addon_id="MemberJourney" version_id="' . $vid . '" version_string="' . attr($vstr) . '">' . cdata($text) . "</phrase>\n";
}
if (!is_dir("$root/languages")) mkdir("$root/languages", 0777, true);
writeXml("$root/languages/ru-RU-member-journey.xml", $x . "</language>\n");

echo "Generated _data for $vstr\n";

if (in_array('--zip', $argv))
{
	$out = "$root/releases";
	if (!is_dir($out)) mkdir($out, 0777, true);
	$zipFile = "$out/MemberJourney-$vstr.zip";
	@unlink($zipFile);
	$zip = new ZipArchive();
	$zip->open($zipFile, ZipArchive::CREATE);
	$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($addonDir, FilesystemIterator::SKIP_DOTS));
	foreach ($it AS $file)
	{
		$rel = substr($file->getPathname(), strlen($addonDir) + 1);
		if (strpos($rel, '_output/') === 0 || strpos($rel, '_releases/') === 0) continue;
		$zip->addFile($file->getPathname(), "upload/src/addons/MemberJourney/$rel");
	}
	$zip->close();
	echo "Built $zipFile\n";
}
