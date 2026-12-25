# Give each product a page

The store can make one public page per product (server 1.4.12 or later). The words and pictures come from a file in the product's repo; the license part (free sign-up, plans, prices, Buy, download) always comes from the store's settings. So write about the product in the file, and never about prices, dates or "free until": those would go out of date.

## 1. Write `product-page.md`

In the top folder of the repo, on the default branch. Without it the store uses `readme.txt` (short description, Description, Screenshots, FAQ) and the pictures in `.wordpress-org/`. That is fine to start with; a file of its own reads better, because a readme is written for people who already found the plugin.

```markdown
---
tagline: Plan a week of dinners in five minutes.
icon: .wordpress-org/icon-256x256.png
website: https://recipe-box.example.com/
documentation: https://recipe-box.example.com/guide/
demo: https://demo.example.com/recipe-box/
support: https://shop.example.com/support/
---

Recipe Box keeps your family's recipes on your own site and turns them into a shopping list. It is for home cooks and food bloggers who want recipes that are easy to find, print and share.

## Features

- **Recipe cards**: photo, ingredients and steps, with servings that scale.
- **Shopping lists**: add a recipe and its ingredients land in the right aisle.
- **Meal planner**: drag recipes onto a week. *Needs a license.*

## Screenshots

![A recipe with scaled servings](.wordpress-org/screenshot-1.png)

![The week planner](.wordpress-org/screenshot-2.png)

## Frequently asked questions

### Does it work with my theme?

Yes. Cards take your theme's fonts and colors.
```

| Part | What the page does with it |
| --- | --- |
| `tagline` | The headline, and the page's excerpt. One sentence: what the product does for someone |
| `icon` | Next to the headline. Left out: `.wordpress-org/icon-256x256.png`, if there is one |
| `website`, `documentation`, `demo`, `support` | Links beside the button. All optional |
| Text before the first `##` | The introduction |
| `## Features` | A list there becomes cards |
| `## Screenshots` | Pictures side by side; the text in `![…]` is the caption |
| `## Frequently asked questions` or `## FAQ` | Each `###` is a question that opens |
| Any other `##` | A section, in the file's order |

The license part comes after the introduction and Features. Understood: headings, lists, **bold**, *italic*, `code`, quotes, tables, links. HTML shows as text and shortcodes never run. Links need a full `https://` address. Pictures must be files in the same repo: PNG, JPEG, GIF or WebP, 5 MB at most, 30 on a page (no SVG, nothing from another site). The store copies them, also from a private repo, so they become public.

## How to write it

- **Read first:** the readme, the code's settings screens and menus, the changelog, the website. Claim only what the released version does. Leave out anything you can't confirm, and tell the owner what you left out.
- **Never make up** reviews, customer numbers, awards or comparisons with other products.
- **Mark what needs a license** (*Needs a license.*) when the product's `premium_features` say so, and only then.
- Lead with what it is for, then features. Three to nine features, each a name and one sentence.
- Questions people really ask before installing: does it work with my theme or builder, where is my data, what happens when I delete it, what does it send elsewhere.
- Use screenshots that exist. If there are none, say which ones would help instead of linking files that aren't there.
- The owner reviews the text before it goes to the default branch: it is their public page.

## 2. Check it

```bash
python3 scripts/check_page.py path/to/repo
```

Names missing pictures, links and headings the page won't use, and prices in the text. Keep the file out of the plugin's zip; customers don't need it (the starter's `build.sh` packs only what the plugin uses).

## 3. Make the page

1. The product is saved on the store with its *GitHub repo*, and the file is on GitHub's default branch. If the repo moves from GitLab or elsewhere by a mirror, wait for the mirror.
2. The owner opens Licenses > Settings > Products > the product's card > **Product page** and clicks **Make the page**. This makes a draft.
3. They look at **Preview**, then **Edit or publish**. Publishing is theirs to do.
4. Optional: put the page's address in the product's **Buy page** (Basics), so the plugin and the emails lead there.

A private repo needs the *GitHub token* on the Client plugins tab.

## Later

- **Text changes:** change the file. The store reads it once a day; **Read again now** does it at once. A read that fails keeps the page as it was, and the card says why.
- **Free to paid:** nothing to change on the page. When a plan's WooCommerce product is published, the plans show; when the free window closes, the form goes.
- **Own words around it:** text added above or below the shortcode in WordPress is never touched.
- **Edit the text here:** puts the text into the page as normal blocks and stops reading the repo; the license part stays live. **Follow the repo again** goes back; the edited text stays under Revisions.
- **On another page:** `[cielo_product_page product="recipe-box"]` is the whole page, and with `part="license"` only the license part.
