# CKEditor 4 plugins

Copies of four CKEditor 4 plugins that the agsci CKEditor 4 setup needs:

| Directory | Version | Composer package |
|---|---|---|
| `link` | 4.16.0 | `ckeditor/link` |
| `fakeobjects` | 4.16.0 | `ckeditor/fakeobjects` |
| `indentblock` | 4.18.0 | `ckeditor/indentblock` |
| `liststyle` | 4.17.1 | `ckeditor/liststyle` |

They used to be downloaded from `download.ckeditor.com`. On 9 December 2026
those URLs started redirecting to a marketing page, which broke every clean
`composer install`. The files here are the unmodified contents of the original
release zips, and `composer.json` installs them from this directory.

Remove this directory and the four package definitions once agsci has moved
to CKEditor 5.
