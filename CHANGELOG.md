# Changelog

Detailed notes for versions before 1.2.0 are in this repository's history, in earlier copies of `README.md`.

## 1.3.2 (December 2026)

- Fixed: a run's image and failure counts shrank when its drafts were sent back or redone.

## 1.3.1 (December 2026)

- The AI is told that collection images are almost never decorative. If you send back an image it called decorative, it is told to describe it.

## 1.3.0 (December 2026)

- Decide for all drafts at once: approve all, send all back with one note, or discard all, across every page. You confirm the number first, and to approve you confirm that you checked the drafts.
- Buttons to mark all drafts on the current page, with single drafts still changeable before you apply.

## 1.2.2 (December 2026)

- The AI now also gets the image's own title or file name, under the same "Also send" choice as the item's title and description. Names that say nothing, such as IMG_1234, are left out.
- Drafts are asked to open with the subject and to name the medium only when it matters.

## 1.2.1 (December 2026)

- AI drafts stay within the length setting more reliably. The AI aims a little shorter and is asked once to shorten a draft that is still too long. Text is never cut off.

## 1.2.0 (December 2026)

- Optional AI drafts from a local model, Gemini, ChatGPT or Claude.
- Runs pause at usage limits and continue later.
- Review page to approve, edit, send back or discard each draft.
- Adds two database tables, `express_alt_text_run` and `express_alt_text_draft`. Back up the database before upgrading.

## 1.1.16 (November 2026)

- People without access see a clear "Access denied" page instead of a server error.

## 1.1.15 (November 2026)

- The module is limited to Global Administrators.

## 1.1.13 and 1.1.14 (October 2026)

- Clear keyboard focus, a skip link and less repetition for screen readers.

## 1.1.12 (October 2026)

- Refreshing after a successful save no longer asks to send the form again.

## 1.1.10 and 1.1.11 (October 2026)

- Changing a reviewed description, here or elsewhere in Omeka S, clears its review. Reviews from older versions need to be confirmed again.

## 1.1.3 to 1.1.9 (October 2026)

- Clickable count cards, a simpler search, image usage guidance and links to each image's public page.

## 1.1.0 to 1.1.2 (October 2026)

- Human review status, progress, search and filters.
- Fixes for errors while saving.

## 1.0.0 to 1.0.3

- First versions: browse images and save many alt texts together.
