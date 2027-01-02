# Kiltau.TranslationStatus

A backend module for Neos CMS, *Management → Translation status*, that shows which translations are missing, outdated or untranslated, and adds missing elements to a translation. It never changes the live site.

Pages that need attention are listed as a tree. An opened page compares the source and the translation of each finding, and links into the editor.

![The page tree with the status filter on the left and one page opened, showing a missing text with its Add button, a text only the German page has, and an outdated and an untranslated one](Documentation/translation-status.png)

## Findings

| Status | Meaning |
|---|---|
| Missing page | The page has no version in the other language |
| Missing element | The page has one, but one of its content elements does not. What is inside a missing element is counted with it. Tethered nodes don't count |
| Outdated | The source text has changed since the translation was saved |
| Untranslated | The translation is the same as the source text, and not empty |

A translation is up to date once it is created from the source, saved on the live site or published, also together with its source, or confirmed with *Confirm* or *Confirm all*. Texts are compared, not dates, so a change that is taken back flags nothing.

Hidden and deleted content, deactivated sites and whatever you may not read are left out.

## Adding missing elements

A page can gain elements in the source language after its translation was created. *Add* creates them in the translation, in your personal workspace:

- The copy is a variant of the same element, so both languages stay connected.
- Everything inside comes along. Hidden content is left out, as its copy would not be hidden.
- The copies hold the source text. Translate them in the editor and publish.
- Until you publish, the module shows them as added. Discarding them in the workspace undoes it.

A missing page has no button, create it in the editor.

## Elements only the translation has

Elements created in the other language on their own are listed on an opened page under *No … counterpart*, named after the source language. They are not findings, as that can be intended, and they do not put a page on the list.

Check them before adding: an element that was built separately in both languages shows up as missing *and* without a counterpart, and adding it leaves the page with two of them. The module cannot connect the two, as Neos cannot change the identity of an element.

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

Run `cr:setup` and the replay again after every update that changes the projection. Confirmations survive a replay. With several content repositories, run both for each with `--content-repository <id>`.

## Configuration

The source language is `en` and the dimension `language`; every other language is a translation of the source. Replay after changing either:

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

All editors (`Neos.Neos:AbstractEditor`) can open the module. To limit it, change the permission for the privilege target `Kiltau.TranslationStatus:Backend.Module.Management.TranslationStatus`. Confirming a translation needs the permission to edit that content. Adding an element needs that permission for the element and for the one it is added to.

## Limits

- If someone translates in their workspace and a newer source text is published before they publish, the translation wrongly counts as up to date.
- A page written in another language first shows that language as outdated once the source is rewritten, unless both are published together.
- One source language and one language dimension.
- Images and references are not compared.
- A node migration that rewrites source texts marks every translation of them as outdated.
- Confirmations are not moved when a dimension value is renamed.

## Development

The module is built on `kiltau/module-ui`. The built files in `Resources/Public/` are committed: after changing a source, run `npm install && npm run build` in the package directory.

Unit tests are in `Tests/Unit`. `Tests/Functional` needs a MariaDB or MySQL database for Flow's `Testing` context.

## License

[MIT](LICENSE)
