# Member Journey for XenForo 2.3

A "Your journey" checklist for new members and a "Welcome back" list for members who return after a long break. Steps tick themselves off from real activity, show XP and progress, and can hand out a [Member Awards](https://github.com/litajoy/awards) award when the list is finished.

## Features (v1.0.0)

- **Two lists** (Admin CP > Users > User customization > Member journey):
  - **New member list**: starts for members who joined within the last *N* days (30 by default) and stays open that long.
  - **Welcome back list**: starts when a member visits after being away for *N* days (60 by default) and stays open for 14 days. Counted steps only count activity since they came back.
  - Each list has its own title, description, on/off switch and optional completion award.
- **Steps** are fully editable: title, description, XP, icon, action button (text + link), display order, whether members can skip it, and how it completes:
  right away, member follows the button, has an avatar, filled in profile (location/website/about/any custom field), has a signature, started N threads, replied in N different threads, gave N reactions, received N reactions, followed N members, wrote N profile posts.
- **Journey page** at `/journey` (a "Your journey" tab appears in the navigation while a list is open): progress ring, percent, steps to go, All / To do / Done tabs, Done and Next up badges, progress bars for counted steps, XP per step and total, action buttons, Skip / Undo skip, and Hide this list.
- **Sidebar widget** on the forum list showing progress, the next step and a Continue button. Move it or add it elsewhere in Appearance > Widgets ("Member journey progress").
- **Alert** when the member finishes a list (opt-out in alert preferences).
- **Member Awards integration (optional)**: pick an award per list. It is given only when every step is done (none skipped) and not again while the member still holds it. If Member Awards is not installed, this is simply hidden.
- **Start for a member**: admins can start or restart a list for any account, for example their own, to try it out.

Default steps are created on install, in Russian if the board's default language is Russian, otherwise in English. Step texts are ordinary text you can edit in any language.

## Lapsed members (v1.1.0)

A third category, for members who used to post and stopped. It runs on its own: nothing to fill in. Settings are on the Member journey admin page (also under Options > Member journey: lapsed members).

- **Pick up where you left off**: members who still visit but have not posted for 180 days (and have at least 5 posts) see a sidebar box on the forum home page with new replies in their old threads and new threads in the forums they used to post in.
- **Joining anniversaries**: an alert on the day they joined, with a link to their first post.
- **"We miss you" email**: for members who stopped visiting 90+ days ago. Only sent to members who allow emails from the forum (*Receive news and update emails*), at most 2 per absence, 30 days apart, with a one-click opt-out link. **Off by default**: switch it on in the settings.
- **"Back in action" award** (optional, Member Awards): given when a lapsed member posts again.
- **Admin list** of lapsed members, most posts first, in two tabs: stopped visiting, and visit but went quiet.

## How starting works

Once an hour per member, on a front-end page view, the add-on records the visit. If the previous visit was longer ago than the welcome back threshold, the welcome back list starts. Otherwise, a member who joined recently and has never had the new member list gets it. Progress is re-checked whenever the member opens the journey page or sees the widget.

## Permissions

| Permission | Default |
| --- | --- |
| Member journey > Use the journey checklist | Every group that can view the forum |
| Admin CP page | Admins with "Manage users" or "Manage member journey" |

## Install

1. Admin CP > Add-ons > **Install/upgrade from archive** and upload `MemberJourney-x.y.z.zip`.
2. Review the steps under Users > User customization > Member journey.
3. Russian text is installed automatically into every Russian language on install and upgrade. Do **not** import a language XML.

## Development

- PHP source: `src/addons/MemberJourney/`
- Templates in `dev/templates/{admin,public}/`, phrases in `dev/phrases.php` (Russian in `dev/phrases_ru.php`, copied into `Translations/ru.php` by the build, which fails if one is missing), other data in `dev/data/`.
- `php dev/build.php --zip` regenerates `_data/*.xml`, `Translations/ru.php` and `releases/MemberJourney-<version>.zip`.
- For a new version, bump `version_id`/`version_string` in `addon.json` and add `upgradeXXXXXXXStepN()` methods to `Setup.php` if the schema changes.
