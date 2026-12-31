# Kiltau.TranslationStatus

A backend module for Neos CMS that shows which translations are missing, outdated or untranslated.

It adds *Management → Translation status* to the backend. The module never changes content. The only thing it stores is which translations editors marked as up to date.

The pages that need attention are listed as a tree, like the document tree of the editor, with the number of findings per status. An opened page shows one line for each missing element and each text: the source, what it was before if it has changed, and the translation. The filter counts the pages per status.

![The page tree with the status filter on the left and one page opened, showing an outdated, an untranslated and a missing text](Documentation/translation-status.png)

## How it works

For every translated text the module records the source text the translation was last saved against. If the source text differs from that, the translation is outdated. Texts are compared, not dates, so a change that is taken back flags nothing.

| Status | Meaning |
|---|---|
| Missing page | The page has no version in the other language |
| Missing element | The page has one, but one of its content elements does not. Tethered nodes don't count |
| Outdated | The source text has changed since the translation was saved |
| Untranslated | The translation is the same as the source text, and not empty |

A translation counts as saved against the current source text when

- it is created from the source,
- it is saved on the live site, or published,
- it is published together with its source, whichever of the two was edited first,
- someone chooses *Confirm* for one text, or *Confirm all* for a page.

Hidden and deleted content is left out, as are deactivated sites and everything the user is not allowed to read. A missing page links to the page in the source language: switch the language there to create it.

## Open in editor

The button in the row of a page opens the page. A finding on a content block has its own button, which also selects the block and scrolls to it. For a missing element it opens the source language, where the block is. The Neos UI cannot select a block by itself, so the package adds a small plugin ([Plugin.js](Resources/Private/Scripts/Plugin.js)). If the block is not in your workspace, only the page opens.

## Which properties are compared

String properties an editor writes inline or into a text field or text area. Properties with the scope `nodeAggregate` are the same in every language and left out. A property can decide for itself. The package excludes the URL path segment of documents this way, as most sites keep it in every language. To compare it as well:

```yaml
'Neos.Neos:Document':
  properties:
    uriPathSegment:
      options:
        translationStatus:
          translate: true
```

## Requirements

- Neos 9.2 or later (9.x), MySQL or MariaDB
- One content dimension for the language

## Installation

Run these in the root of your Neos installation:

```bash
composer require kiltau/translation-status
./flow flow:cache:flush
./flow doctrine:migrate
./flow cr:setup
./flow subscription:replay Kiltau.TranslationStatus:TranslationProjection --force
./flow resource:publish
```

`doctrine:migrate` creates the table for the confirmations, `cr:setup` those of the projection. The replay fills the latter from the events that already exist. Run `cr:setup` and the replay again after every update that changes the projection. Confirmations survive a replay.

With several content repositories, run `cr:setup` and the replay for each with `--content-repository <id>`.

## Configuration

The projection is registered in the `default` content repository preset. The source language is `en` and the dimension `language`; every other language is a translation of the source. Replay after changing either:

```yaml
Neos:
  ContentRepositoryRegistry:
    presets:
      default:
        projections:
          'Kiltau.TranslationStatus:TranslationProjection':
            options:
              languageDimension: language
              sourceLanguage: en
```

## Access

All editors (`Neos.Neos:AbstractEditor`) can open the module. To limit it, change the permission for the privilege target `Kiltau.TranslationStatus:Backend.Module.Management.TranslationStatus`. Confirming a translation needs the permission to edit that content.

## Limits

- If someone translates in their workspace and a newer source text is published before they publish, the translation wrongly counts as up to date.
- A page written in another language first shows that language as outdated once the source is rewritten, unless both are published together.
- One source language and one language dimension.
- Images and references are not compared.
- A node migration that rewrites source texts marks every translation of them as outdated.
- Confirmations are not moved when a dimension value is renamed.
- The module uses Fusion components that `neos/workspace-ui` marks as internal, so check it after Neos updates.

## Development

Fusion is in `NodeTypes/`: one prototype per file in `Component/<Name>/`, controller views in `Actions/`.

The sources of the styles and scripts are in `Resources/Private/`. The built files in `Resources/Public/` are committed, so that installations need no asset build. After changing a source, run in the package directory and commit the result:

```bash
npm install
npm run build
```

## License

[MIT](LICENSE)
