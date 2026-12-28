# Express Alt Text for Omeka S

**Make every image in your collection accessible, without the endless clicking.**

Express Alt Text puts all your images on one page, so you can see what is missing alt text and fix it right there. If you have a big backlog, an AI can write the first drafts for you. A person always has the final say.

It is free, open source, and made for libraries, archives and museums.

[Get started](#get-started) · [See how much time it could save](#how-much-time-could-it-save) · [Share feedback](#tell-us-what-you-think)

<!-- The pictures use full addresses because omeka.org also shows this README. To replace one, commit the new picture, then put that commit's ID in its address here. -->

![The review page, with buttons to mark every draft at once and three AI drafts beside their images. Two are marked Approve. The third is marked Send back, with the note "Mention the dog in the foreground".](https://raw.githubusercontent.com/Tyjmz/ExpressAltText/45f7807c13ef9292c1cca785d2866b11b929ea06/docs/images/review.jpg)

## Why use it?

In Omeka S on its own, changing one image's alt text can mean following five or six links. Multiply that by a few thousand images and it never gets done.

- **Everything on one page.** Browse, search, edit and save many images together.
- **See your progress.** Know how many images are empty, written and reviewed.
- **Optional AI drafts.** Use a free local model, Gemini, ChatGPT or Claude.
- **Quick to review.** Check drafts one by one, or mark a whole page at once and change the few that need it.
- **You stay in charge.** No draft reaches your site until a person approves it.
- **Works with small budgets.** When a usage limit is reached, the run pauses, keeps its place and carries on later.

## How much time could it save?

In our first test on a real collection, one person reviewed 10 Gemini drafts in **under 2 minutes**. That is about 12 seconds per image. After three runs, 60 images on that site have approved alt text, and no image failed.

If writing alt text by hand takes about 2 minutes per image, this is what that pace would mean:

| Images | Writing by hand | Reviewing AI drafts | Staff time saved | AI fees |
| ---: | ---: | ---: | ---: | ---: |
| 1,000 | 33 hours | 3 hours | **30 hours** | under $1 |
| 10,000 | 333 hours | 33 hours | **300 hours** | about $6 to $9 |

**These are estimates, not promises.** Only the review time was measured, with one person and the first 10 images. The 2 minutes to write one by hand is an example figure. Images with names, places or handwriting to check will take longer. At 30 seconds per review, 10,000 images would still save about 250 hours.

To use your own numbers:

> hours saved = images × (seconds to write one − seconds to review one) ÷ 3,600

AI fees are for a paid Gemini 3.5 Flash-Lite key, at about 1,800 tokens per image and [Google's prices](https://aistudio.google.com/docs/pricing) in December 2026. Drafts you send back are written again, which adds to the cost. A local model has no fee per image.

**Timed it on your own collection?** [Please tell us](https://github.com/Tyjmz/ExpressAltText/issues/new?title=Our%20time%20per%20image). Real numbers from more institutions will make this table better.

## Take a look

### Edit everything in one place

Filter by empty, written or reviewed. Edit as many descriptions as you like, then save them together. If someone later changes a reviewed description, it goes back to "Needs human review".

![The image editor. Cards at the top count 18 images: 10 with empty alt text, 8 with alt text, 11 needing review and 7 reviewed. Below, each image has an alt text box and a "Mark as human reviewed" checkbox.](https://raw.githubusercontent.com/Tyjmz/ExpressAltText/45f7807c13ef9292c1cca785d2866b11b929ea06/docs/images/editor.jpg)

### Let AI write the first drafts

Choose which images and how many, then press **Start writing drafts**. You can close the page while it works.

![The "Start a run" form, with choices for images with empty alt text, images sent back or specific media IDs, and a limit of 10 images.](https://raw.githubusercontent.com/Tyjmz/ExpressAltText/45f7807c13ef9292c1cca785d2866b11b929ea06/docs/images/start.jpg)

### Approve, edit or send back

Approve a good draft, or edit it first. If one misses the point, send it back with a note, and the AI tries again in the next run. The picture at the top of this page shows this step.

Reviewing a big batch? Mark every draft on the page with one button, then change the few that need it. Or decide for all waiting drafts at once: approve them, send them back with one note, or discard them. "Approve all" skips drafts without text and images whose alt text someone changed in the meantime.

### Reach a limit? Pick up where you left off

Free and low-cost AI plans have limits. The run stops safely, tells you why and continues later, so your team can get on with other work.

![A paused run showing 8 of 17 images finished, the reason "Usage limit reached", the time it can continue, and buttons to resume or cancel.](https://raw.githubusercontent.com/Tyjmz/ExpressAltText/45f7807c13ef9292c1cca785d2866b11b929ea06/docs/images/paused.jpg)

*The screenshots show a demo site with public domain images from [Smithsonian Open Access](https://www.si.edu/openaccess). The drafts in them were prepared for the demo.*

## Get started

You need Omeka S 4 and a Global Administrator account.

1. **Back up your database**, and try the module on a test site first if you can.
2. Download the module ZIP from the [latest release](https://github.com/Tyjmz/ExpressAltText/releases/latest).
3. Unzip it into Omeka's `modules` folder, so that you have `modules/ExpressAltText/Module.php`.
4. In Omeka S, open **Modules** and press **Install**. If you are updating, replace the old files and press **Upgrade**.
5. Open **Express Alt Text** in the admin menu.

That is all you need to edit alt text by hand. The AI is off until you set it up.

### Turn on AI drafts (optional)

1. Open **AI settings** and choose a provider.
2. Press **Save and test the connection**.
3. Open **AI drafts** and start with 10 images.

| Provider | Cost | What you need | Tested with the real service? |
| --- | --- | --- | --- |
| Local model (Ollama, LM Studio or similar) | Free | A model that reads images, on a machine your Omeka S server can reach | Not yet |
| Gemini | Free daily allowance, or paid | A [Google AI Studio key](https://aistudio.google.com/apikey) | Yes, three runs of 10 to 50 images |
| ChatGPT | Paid | An OpenAI API key, billed separately from a ChatGPT plan | Not yet |
| Claude | Paid | An Anthropic API key, billed separately from a Claude plan | Not yet |

If Google AI Studio is blocked for your work account, ask your IT team to turn it on.

![The AI provider settings, listing a local model marked Free, Gemini marked "Free daily allowance, or paid", and ChatGPT and Claude marked Paid.](https://raw.githubusercontent.com/Tyjmz/ExpressAltText/45f7807c13ef9292c1cca785d2866b11b929ea06/docs/images/settings.jpg)

## Tell us what you think

This is a young project, and your experience shapes what comes next. **[Open an issue on GitHub](https://github.com/Tyjmz/ExpressAltText/issues/new)** to report a problem, suggest an idea or just say how it went. Small comments and beginner questions are welcome.

It would especially help to hear:

- Did it work with **ChatGPT, Claude or a local model**? Which model did you use?
- How good were the drafts for **your** kind of collection?
- How long did reviewing take per image?
- How does it work with your **screen reader** or keyboard?

Please leave out API keys and private images, because issues are public.

## Good to know

<details>
<summary><strong>Privacy: what gets sent to the AI?</strong></summary>

Nothing, unless you set up a provider and start a run. Then the image goes to the provider you chose, along with the item's title and description and the image's own title or file name, unless you turn that off. Names that say nothing, such as IMG_1234, are left out. Private images are skipped unless you include them.

Google may use images sent on its free tier to improve its products. For sensitive or restricted material, use a local model or check the provider's terms first. With a local model, images go only to the server address you enter.

</details>

<details>
<summary><strong>Keeping API keys out of the database</strong></summary>

Keys typed on the settings page are stored unencrypted in the Omeka S database. To avoid that, add this to Omeka's `config/local.config.php`:

```php
'express_alt_text' => [
    'api_keys' => ['gemini' => 'your-key'], // or openai, anthropic, local
],
```

</details>

<details>
<summary><strong>Continuing a paused run automatically</strong></summary>

Short waits are handled for you. After a daily or monthly limit resets, the run continues when any of these happens:

- The free [Cron module](https://omeka.org/s/modules/Cron) runs its "Continue paused AI alt text" task.
- A server cron job runs `0 * * * * php /path/to/omeka-s/modules/ExpressAltText/data/scripts/resume.php`
- A Global Administrator opens the AI drafts page or presses **Resume**.

If the account is out of credit or the key is wrong, fix that first, then press **Resume**.

</details>

<details>
<summary><strong>How the AI is asked to write</strong></summary>

The instructions draw on [W3C's image tips](https://www.w3.org/WAI/tutorials/images/tips/) and [this guide to good and bad alt text](https://www.wcag.com/blog/good-alt-text-bad-alt-text-making-your-content-perceivable/). The AI is asked to be concise, open with the subject instead of the medium and avoid guessing names, places or dates. You can set the language and length, and add your own house rules.

AI still makes mistakes, which is why every draft waits for a person. In our own test, one draft described feathers that were not in the picture, and the reviewer fixed it before approving. Text is never cut off, so a draft can sometimes run over your length setting. The page marks those.

</details>

<details>
<summary><strong>Current limits</strong></summary>

- Only Global Administrators can use the module.
- Search covers media IDs and existing alt text, not titles.
- Your theme must use Omeka's own alt text field for the text to appear on public pages.
- "Reviewed" is a tracking label, not proof of WCAG conformance. Decorative images may correctly have empty alt text.
- Very large collections, remote file storage and AI drafts with a screen reader have not been tested yet.
- Background jobs must work on your server for AI drafts. Check Omeka's **Jobs** page if nothing happens.

</details>

<details>
<summary><strong>Uninstalling</strong></summary>

Uninstalling removes saved AI keys and drafts. Alt text you have saved stays in Omeka S.

</details>

## Credits

Created and maintained by **Tyler M. James**, software engineering student at the Cal Poly Humboldt Library Innovations Hub.

Built with help from AI coding tools (OpenAI's ChatGPT and Anthropic's Claude), under Tyler's direction and testing.

[MIT license](https://github.com/Tyjmz/ExpressAltText/blob/main/LICENSE) · [What changed in each version](https://github.com/Tyjmz/ExpressAltText/blob/main/CHANGELOG.md)
