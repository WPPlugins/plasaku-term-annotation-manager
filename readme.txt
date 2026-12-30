=== Plasaku Term Annotation Manager ===
Contributors: plugear
Tags: annotation, tooltip, glossary, footnote, terms
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Explain jargon in place: keep a dictionary of terms and show them as tooltips, annotation boxes or footnotes. Posts store only a small mark.

== Description ==

Specialist writing is full of words that some readers know and others do not.
Plasaku Term Annotation Manager lets you keep those words in one dictionary and
attach an explanation to each of them. Annotate a term in your content — by
hand from the editor toolbar, or by inserting the occurrences the term scan
finds — and the reader gets the explanation in the form you chose: a tooltip,
an annotation box, or a footnote at the end of the article.

**Your posts carry only a small mark.** When you annotate a word, the editor
wraps it in a lightweight `<span class="cam-anno">` with a few `data-cam-*`
attributes, and that is saved when you update the post. Tooltips, annotation
boxes, footnote lists and their numbering are generated when the page is
displayed, and nothing is written back to your posts at that point. Excerpts
and RSS feeds show the plain words, without explanations or footnote numbers.
The plugin never edits a post on its own. If you deactivate it, the marks stay
in your posts and simply show as plain text.

= Three ways to show an explanation =

* **Tooltip** — the explanation appears when the reader hovers over, focuses
  or taps the term.
* **Annotation** — an annotation box with the explanation is shown right after
  the paragraph that contains the term, so it is always visible.
* **Footnote** — the term gets a numbered reference and the explanation is
  collected into a footnote list at the end of the content.

Each term carries its own default format, and you can override the format, the
text or the link for a single annotation from the editor toolbar. The look of
all three — colors, font size, the footnote heading, and whether tooltips
animate — is set once on the settings screen.

= The term dictionary =

Every term is stored as its own entry with:

* **Term name** and **Reading**, so a glossary can be sorted by reading.
* **Short description** — the explanation shown in tooltips, annotation boxes
  and footnotes.
* **Full description** — a longer explanation for the glossary page. Structured
  data uses it when the short description is empty.
* **Aliases** — spelling variants and inflections that should be treated as the
  same term.
* **Reference URL**, linked as "Learn more" for readers who want to go deeper.
* **Categories**, **Default display format**, an enabled/disabled switch, and a
  switch for whether the term is listed in the glossary.

Terms are managed on a two-pane screen where adding, editing and deleting all
happen without a page reload. Select several terms to enable or disable them,
assign or unassign a category, change their default display format, or delete
them in one go.

**The number of terms you can register is not limited.** A few places list or
read only part of a very large dictionary: see "How many terms can I register?"
below.

= Your content stays intact =

Annotating text is only safe if the plugin knows where *not* to go. Annotations
are never shown inside links, buttons or code (preformatted text and verse
included), form fields, scripts or styles. Annotations you add by hand inside a
heading are not shown unless you allow them on the settings screen. Term
detection always skips headings, as well as button, embed and navigation blocks,
and you can add your own CSS selectors (`.class`, `#id`, or a tag name) for
regions it must not touch. Shortcodes are left intact too: inserting detected
terms does not put a mark inside a shortcode tag or its attributes, or between
an opening and a closing shortcode tag, and the editor toolbar refuses to
annotate a selection that overlaps a shortcode tag.

Detection itself is plain logic, not a language model. It looks at the
characters right before and after a word, and each term can carry its own
matching settings (match mode, Japanese and alphanumeric boundaries, case
sensitivity, whole-word matching and priority). By default, a term is not found
when a Japanese character, a letter from A to Z or a digit touches it, which
suits text with spaces between words. For terms in Japanese text, choose
**Loose** as the match mode or turn off **Exclude when surrounded by Japanese
characters** (see "Terms in Japanese text are not found." below).

= Finding terms in an article =

In the block editor, the **Term detection candidates** panel scans the article
you are working on, shows which registered terms occur in it, and lets you
insert the ones you want — one at a time or all at once. You choose how many
occurrences get a mark: the first one only, once per paragraph, or all of them.
For the first one only, the first occurrence is counted over the whole article,
and a mark already linked to the term counts as one, so a term that is already
annotated is not inserted again; once per paragraph works the same way within
each paragraph.

Marks are inserted into paragraphs, list items, quotes and pull quotes, not into
places such as table cells or captions (annotate those by hand). When a term's
first occurrence is in such a place, **First occurrence only** does not move the
mark to a later occurrence: the term is not inserted, and the panel tells you
why. Term names and aliases of two characters or fewer, such as "AI", are not
detected; annotate those by hand too. Inserting adds the same small mark as
annotating a word by hand; nothing is inserted until you click, and nothing is
saved until you update the post.

= Glossary page =

List your terms on a page with the `[plg_cam_glossary]` shortcode or the
**Glossary** block:

`[plg_cam_glossary sort="kana" format="short" columns="2"]`

Sort by reading, by category or by term name; show the short description, the
full description or both; lay it out in one to four columns; and restrict it to
a single category. Disabled terms and terms you have excluded from the glossary
are left out. The glossary uses the accent color and the annotation box border
color you set for the display template.

= Structured data =

On a single post or page that contains annotations linked to registered terms,
the plugin can output schema.org JSON-LD (`DefinedTerm`) for those terms in the
document head, so search engines and other consumers can read what they mean.
If you select your glossary page on the settings screen, that page also gets
a `DefinedTermSet` of all the terms included in the glossary. Other pages without
annotated terms get nothing. Structured data is on by default and can be
turned off.

= What the Pro version adds =

Everything above is included in this version. The Pro version, Plasaku Term
Annotation Manager Pro, adds workflow on top. The Pro version is currently
available in Japanese only.

* **Site-wide scanning and bulk apply** — scan your posts in the background,
  review the detected terms in one report, approve the ones you want in bulk
  and apply them site-wide without editing the posts. The most recent approval
  can be undone with one click.
* **Dictionary import and export** — move the dictionary between sites as JSON.
* **AI-assisted drafting** — generate a first draft of a term's short and full
  descriptions (requires an AI service connected to your site).
* **Automatic updates and direct support.**

Terms you create here carry over as they are: both versions use the same post
type, meta keys and options. Only one of them runs at a time, so to switch,
install and activate the other version first, then deactivate and delete the
one you no longer use — and keep **Delete all data of this plugin on
uninstall** turned off while you switch (see "How do I switch to the Pro
version (or back)?" below).

Details: https://plugear.net/plugins/content-annotation-manager/

== Installation ==

1. Upload the plugin to `/wp-content/plugins/plasaku-term-annotation-manager/`,
   or install it from **Plugins → Add New** in your dashboard.
2. Activate it through the **Plugins** screen.
3. Go to **Term Annotations → Terms** and add your first term: the term
   name and a short description.
4. Open a post in the block editor and click **Scan the content** in the
   **Term detection candidates** panel of the sidebar, then insert the terms
   you want. Or select a word, open the **More** (▾) menu in the block toolbar
   and choose **Annotation**.
5. Adjust colors, exclusion rules and structured data under
   **Term Annotations → Settings**.

= Requirements =

* WordPress 6.3 or later
* PHP 8.1 or later

== Frequently Asked Questions ==

= Does this modify my posts? =

Only where you ask it to. Annotating a word — by hand or by inserting a detected
term — adds a small `<span class="cam-anno">` mark around that word in the
block, and it is saved when you update the post. The plugin never edits your
posts by itself and never writes to them while pages are displayed; tooltips,
annotation boxes, footnotes and their numbering are generated at display time.
If you deactivate or delete the plugin, the marks remain in your posts and show
as plain text. To take one out, select the word in the editor and choose
**Remove annotation**.

= Why do the marks and the code say `cam`? =

The name `cam` is short for Content Annotation Manager, the plugin's earlier
name; the `plg_cam_` prefix, the CSS classes, the asset file names and the marks
saved in your posts (`cam-anno`, `data-cam-*`) are built from it.

= Who can manage terms? =

Users who can edit other people's posts: Editors and Administrators by default.
They can add, edit and delete every term and category. Contributors and Authors
cannot open the term management screen, not even for terms they created; in the
editor, they can annotate their own posts with the registered terms.

= How many terms can I register? =

The number of terms you can register is not limited. A few places list or read
only part of a large dictionary:

* The term management screen lists 100 terms per page.
* Term detection reads the first 500 terms in order of term name. The **Term
  detection candidates** panel does not limit the number of candidates, but it
  cannot process a post whose content is larger than 512 KB.
* A glossary shows the first 500 terms in order of term name (of the category,
  if you restrict it to one) and says so when there are more.
* The search in the annotation toolbar shows up to 20 matching terms.

= Does it send my content anywhere? =

No. Detection is local logic inside your site. The plugin makes no outbound
HTTP requests.

= Will it annotate text inside links or headings? =

Not inside links: links, buttons, code, form fields, scripts and styles are
always excluded. Term detection always skips headings too. An annotation you add
by hand inside a heading is not shown, unless you turn off **Do not show
annotations added by hand inside headings** on the settings screen. You can also
add your own CSS selectors for anything else that term detection must leave
alone.

= What about terms inside shortcodes? =

When you insert detected terms, no mark is put inside a shortcode tag
(the `[name attribute="…"]` part), even if the shortcode is not registered — for
example, because the plugin that provides it is deactivated. The text between an
opening and a closing tag (`[name]…[/name]`) is skipped as well, also when the
tags are in Shortcode or Custom HTML blocks. Because shortcodes are recognized
by their square brackets, words inside square brackets in your text, such
as `[see note 1]`, are not marked either.

When you annotate text by hand from the editor toolbar, a selection that
overlaps a shortcode tag, or square brackets like the ones above, is refused
with the reason shown; use other brackets if you want to annotate a word there.
Text between an opening and a closing tag can still be annotated by hand. The
toolbar checks only the block you are editing, so it warns about this only when
both tags are in that block.

= The same word is annotated too many times in one article. =

The plugin does not annotate every occurrence on its own: a word is annotated
where a mark has been inserted. When you insert detected terms from the editor,
the **Insertion scope** decides how many occurrences get a mark: **First
occurrence only** (the default), **Once per paragraph** or **All occurrences**.
With the first two, a mark already linked to the term counts, so inserting the
term again does not add another one. To remove an extra one, select the word
and choose **Remove annotation**. (The per-term **First occurrence only** switch
is used only for terms applied by the Pro version's site-wide batch: when the
page is displayed, and when **Apply to the content** writes them into the
post.)

= Does it work with languages other than Japanese? =

Yes. In languages that put spaces between words, terms are found with the
default settings, and each term can be matched case-sensitively or as a whole
word only. The interface is in English and can be translated into other
languages on translate.wordpress.org.

= Terms in Japanese text are not found. =

With the default match mode (**Standard**), a term is not found when a Japanese
character comes right before or after it, as in most Japanese sentences. In the
detection settings of the term, choose **Loose** or turn off **Exclude when
surrounded by Japanese characters**. The term is then found inside longer words
too. Term names and aliases of two characters or fewer are not found with any
setting; annotate those by hand.

= Can I put the glossary on a normal page? =

Yes. Insert the **Glossary** block, or place the `[plg_cam_glossary]` shortcode
on any post or page. If it is on a page and you also select that page as the
**Glossary page** on the settings screen (and structured data is on), the page
outputs a `DefinedTermSet` of all the terms included in the glossary.

= What happens to my terms if I uninstall the plugin? =

Nothing is deleted by default. If you want a clean removal, turn on **Delete
all data of this plugin on uninstall** on the settings screen before you delete
the plugin. Every term, the plugin's settings and the records it keeps on your
posts are then removed. Term categories and the annotation marks already saved
in your posts are left as they are. Data that only the Pro version uses, such as
its license and scan results, is left as well while the Pro version is installed,
even if it is not active; otherwise it is removed too. On a multisite network,
only the data of the main site is removed.

Do not turn this on when you are only switching between the free and Pro
versions. If you delete one of them with this setting on before the other one
is active, the deletion erases the terms the other version is meant to take
over. While the plugin is active and the setting is on, the **Plugins** screen
shows a warning under this plugin; it disappears once the plugin is
deactivated.

= I have the Pro version. Can I run both? =

Only one of them runs at a time. Both versions are built from the same code and
use the same post type, options and text domain, so they cannot be loaded
together: while the Pro version is active, this version stands down and shows a
notice saying so. The Pro version includes everything this one does. Your data
carries over when you switch — see the next question.

= How do I switch to the Pro version (or back)? =

1. Go to **Term Annotations → Settings** and make sure **Delete all data of
   this plugin on uninstall** is turned off.
2. Install and activate the other version: upload the Pro version as a zip, or
   install the free version from **Plugins → Add New**.
3. On the **Plugins** screen, deactivate and then delete the version you no
   longer use.

Your terms, categories and settings are picked up as they are. Because the
other version is already active when you delete the old one, the deletion
leaves them alone. If the delete-all setting is on and you delete the current
version before the other one is active, every term is erased before the other
version can take it over.

Terms that the Pro version's site-wide batch applied to your posts are still
shown after you switch to the free version. To turn them into ordinary marks in
a post, open it in the editor and click **Apply to the content** in the **Term
detection candidates** panel: the marks are placed where the public page shows
the annotations, and the change is saved when you update the post. A term whose
annotation is shown where a mark cannot go, such as in a table cell or inside a
shortcode, stays applied as before.

== Screenshots ==

1. The term management screen. Terms are listed on the left and edited on the right without a page reload.
2. Editing a term: reading, short and full description, aliases, reference URL, categories and default display format.
3. Per-term detection settings: match mode, boundary rules, case sensitivity and priority.
4. Scanning the post you are editing and inserting the detected terms.
5. A tooltip on the front end.
6. An annotation box and the footnote list at the end of an article.
7. A glossary page built with the Glossary block.
8. Settings: display template colors, exclusion rules, structured data, the glossary page and uninstall behavior.

== Changelog ==

= 1.0.3 =
* The plugin is renamed to Plasaku Term Annotation Manager. Its folder and text domain are now `plasaku-term-annotation-manager`.

= 1.0.2 =
* The **Term Annotations** menu is placed after the WordPress menus, together with the menus of other plugins, instead of below **Comments**.

= 1.0.1 =
* Only users who can edit other people's posts (Editors and Administrators by default) can manage terms and categories. Contributors and Authors can no longer manage them, including the terms they created. They can still annotate their own posts with the registered terms.
* Terms and their categories are no longer available through the core REST API (`/wp/v2/`).
* Password-protected terms are no longer shown to visitors or in the editor, and structured data is no longer output for password-protected posts.
* Structured data lists only the terms whose annotations are shown on the page, and includes the URL of the glossary page only while that page is public.
* Annotations are no longer added to the password form of a protected post.
* Saving a term keeps backslashes and `&` as they were entered, and the links of reference URLs that contain `&` are no longer broken.
* Terms whose names contain `&` or quotation marks are found in the content, and their names are output as entered.
* The term list is split into pages of 100 terms, and the total counts the terms on all pages.
* The candidate panel shows the reason when a scan or an insertion fails.
* The **Go to the term** link in the candidate panel is shown only to users who can manage terms.
* The exclusion rules on the settings screen list only the rule that can be turned off. Links, buttons and code have always been excluded.
* The glossary block no longer shows the **Heading level** setting, which had no effect.
* Descriptions on the term management screen match what each field does, and explain the settings for terms in Japanese text.
* The colon after the term in an annotation box follows the language of the page.
* Deleting this plugin with **Delete all data of this plugin on uninstall** turned on keeps the data that only the Pro version uses while the Pro version is installed, even if it is not active.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.3 =
The plugin is renamed to Plasaku Term Annotation Manager and installs into the plasaku-term-annotation-manager folder.

= 1.0.2 =
The Term Annotations menu moves below the WordPress menus, after Settings.

= 1.0.1 =
Only Editors and Administrators can now manage terms. Terms are no longer exposed through the core REST API, and password-protected terms and posts no longer appear in structured data.

= 1.0.0 =
First release.
