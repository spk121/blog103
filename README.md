# Blog 103

This is a Gopher blog static site generator.  The actual generator is
a PHP webapp, so you can edit the site on the web and then publish
it as a static gopher site.

It gives you four screens behind one login — a list of entries, an editor, a
media library, and a publish button that renders everything into a static
[gopher](#the-gopher-site) site.

## Requirements

- PHP 8.6 or newer, with `pdo_sqlite`, `fileinfo`, `session` and `json`
- `mbstring` is used when present but is not required
- Apache with `.htaccess` enabled, or the nginx equivalent (see [Locking down
  the directories](#locking-down-the-directories))

## Install

1. Copy the files into your web root.
2. Create your account from the command line:

   ```
   php setup.php
   ```

   It prompts for a username and password, hashes the password with
   `password_hash()`, and writes `data/author.auth` with mode 0600. It also
   creates the database and, along the way, creates `data/` and `uploads/`
   (owned by whichever user ran the command).

3. Create `gopher/` and make it, `data/`, and `uploads/` writable by the web
   server user. Publishing creates release directories and swaps the `current`
   symlink inside `gopher/`:

   ```
   mkdir -p gopher/releases
   chown -R www-data data uploads gopher     # or whatever user PHP runs as
   chmod 755 data uploads gopher gopher/releases
   ```

4. Open `login.php`.

There is no registration page and no user table, by design. The only way to
create or change the account is to run `setup.php` on the server.

Once step 3 has handed `data/` to the web server, run `setup.php` as that
user from then on, for example `sudo -u www-data php setup.php`. The
credentials file is readable by its owner only, so a copy written by anyone
else would lock the web server out. `setup.php` checks this and refuses to run
as a user who does not own `data/`, `author.auth` or `blog.sqlite`.

## Docker

Build and run the app with its bundled Apache HTTP server and gopher server:

```bash
docker build -t blog103 .
docker volume create blog103-data
docker volume create blog103-uploads
docker volume create blog103-gopher
docker volume create blog103-guestbook
docker volume create blog103-guestbook-secret
docker run -d --name blog103 -p 80:80 -p 70:70 \
    -v blog103-data:/var/www/html/data \
    -v blog103-uploads:/var/www/html/uploads \
    -v blog103-gopher:/var/www/html/gopher \
    -v blog103-guestbook:/var/lib/blog103-guestbook \
    -v blog103-guestbook-secret:/var/lib/blog103-guestbook-secret \
    blog103
```

Named volumes keep the credentials file, SQLite databases, uploaded media and
rendered gopher site outside the container's writable layer, so stopping or
removing the container (`docker rm`) never deletes them. Skipping the `-v`
flags — or using `--rm` without volumes — means all of that state is lost the
moment the container is removed.

The SQLite database is `blog.sqlite` in the `blog103-data` volume. You can
stop, rebuild, remove, and recreate the container without losing it, provided
the replacement `docker run` command mounts the same named volumes shown
above. Do not remove `blog103-data` with `docker volume rm`, or prune unused
named volumes with `docker volume prune --all`, unless you intend to delete the
database. Keep the other volumes as well to preserve uploads, the rendered
gopher site, and the guest book.

Back up the live SQLite database with SQLite's backup command, which includes
uncheckpointed WAL changes. Store the resulting file somewhere protected:

```bash
docker exec blog103 sqlite3 /var/www/html/data/blog.sqlite \
  ".backup '/var/www/html/data/blog.sqlite.backup'"
docker cp blog103:/var/www/html/data/blog.sqlite.backup ./blog.sqlite.backup
docker exec blog103 rm /var/www/html/data/blog.sqlite.backup
```

Publishing never renames `/var/www/html/gopher` itself — each publish writes
into a fresh `releases/<token>` directory underneath it and atomically swaps
a `current` symlink onto it — so mounting a volume there does not break the
publish button; gophernicus is configured to serve `gopher/current`.

The HTTP admin lives at `http://localhost/login.php`, and the rendered gopher
site is served on `gopher://localhost/` (port 70). To create the initial admin
account inside the container, run `setup.php` as the web server's user, not
as root:

```bash
docker exec -it -u www-data blog103 php /var/www/html/setup.php
```

Run as root, it would write a credentials file and database that Apache
cannot read, so `setup.php` refuses and tells you which user to use.

The image turns `display_errors` off and logs PHP errors instead, so read them
with `docker logs blog103`.

### The published image

Every change to `master` that passes the tests is published as
`ghcr.io/spk121/blog103`, for x86-64. To use it, replace the `docker build` command
above with these and run the rest as shown. Set `tag` to the newest version on
the [package's page](https://github.com/spk121/blog103/pkgs/container/blog103),
or to `alpha` while there is no version; `alpha` is not updated after that.

```bash
tag=alpha
docker pull ghcr.io/spk121/blog103:$tag
docker tag ghcr.io/spk121/blog103:$tag blog103
```

The image's tag is the highest git tag of the form `v1.2.3` in the history of
`master`, or `alpha` while there is none. Later changes to `master`
overwrite the image under the same tag until there is a new version tag. The
tag is looked up when the image is published, so push a new version tag
together with its commit (`git push --atomic origin master v1.2.3`), or re-run
the latest *Container* workflow afterwards.

## Files

```
config.php      paths, limits, upload whitelist, session hardening
helpers.php     escaping, CSRF, flash messages, UTC/local dates, URL cleaning
db.php          connection, schema, every query
auth.php        credentials file, login throttle, session guard
layout.php      shared page chrome
setup.php       CLI account creation (refuses to run over HTTP)
import.php      CLI import of entries and media from plain files
export.php      CLI export of entries and media to plain files
port.php        the plain-file format that import and export share
cli.php         shared start-up for the CLI scripts: no HTTP, right user
tools/          converters from old blog formats (deny all over HTTP)
tests/          checks to run from the command line (deny all over HTTP)
paginate.php    lays out auto-wrapped entry text as numbered gopher pages
guestbook.php   the guest book: checks, swear filter, storage, gopher menu
guestbook-cgi.php  what the gopher server runs for each guest book request

gopher.php      the static gopher renderer
login.php       sign in
logout.php      sign out
index.php       entry list: create, edit, show/hide, delete
entry.php       the editor
media.php       upload, view, delete media
signatures.php  read and delete guest book entries
publish.php     the publish button and its report

admin.css
data/           blog.sqlite, author.auth, login-throttle.json  (deny all)
/var/lib/blog103-guestbook/ guestbook.sqlite, errors.log  (shared with the gopher server)
/var/lib/blog103-guestbook-secret/ key  (separate from database backups)
uploads/        media files                                    (no scripts)
gopher/         the rendered gopher site: releases/<token>/ and a current symlink
```

`data/` and `uploads/` are created on first run, each with an `.htaccess`
guard. Every request checks that the guard is in place. If it cannot be
written, the request fails with an error rather than leaving the directory
unprotected. Guards the app wrote itself start with a `# Written by blog admin`
line and are kept up to date. Delete that line if you edit the file and want
your version left alone.

## Settings

All in `config.php`:

| Constant | Default | Notes |
| --- | --- | --- |
| `APP_NAME` | `Blog admin` | Shown in the top bar and page titles |
| `APP_TIMEZONE` | `America/Los_Angeles` | **Change this.** Times are stored UTC and shown in this zone |
| `MAX_MEDIA_PER_ENTRY` | 4 | Also enforced by a CHECK constraint, so changing it needs a migration |
| `MAX_LINKS_PER_ENTRY` | 4 | Same |
| `MAX_PIN` | 999 | Highest pin number. Also enforced by a CHECK constraint |
| `MAX_UPLOAD_BYTES` | 32 MB | Must be under PHP's `upload_max_filesize` and `post_max_size` |
| `MAX_TITLE_CHARS` | 200 | Checked on the server as well as in the form |
| `MAX_BODY_CHARS` | 200,000 | Same |
| `MAX_LINK_LABEL_CHARS` | 120 | Same |
| `MAX_LINK_URL_BYTES` | 2,000 | Same |
| `SESSION_IDLE_SECONDS` | 8 hours | Idle timeout |
| `LOGIN_MAX_FAILURES` | 8 | Then a 15-minute lockout |
| `ALLOWED_UPLOAD_TYPES` | jpeg, png, gif, webp, avif, mp3, ogg, wav, flac, m4a, mp4, webm, ogv, mov | Keyed by the MIME type `fileinfo` reports |

Gopher output, same file:

| Constant | Default | Notes |
| --- | --- | --- |
| `GOPHER_DIR` | `<blog>/gopher` | Each publish writes `releases/<token>/` and repoints the `current` symlink. Serve `current` |
| `GOPHER_HOST` | `localhost` | **Change this.** Written into every menu line |
| `GOPHER_PORT` | 70 | Same |
| `GOPHER_SELECTOR_BASE` | `''` | Set to `/blog` if the site is not at your gopher root |
| `GOPHER_TITLE` | `A gopher blog` | Heading at the top of every menu |
| `GOPHER_ENTRIES_PER_PAGE` | 30 | Past this, menus gain next/previous links |
| `GOPHER_LINK_PREVIEW_CHARS` | 40 | Characters of the text shown in its menu line |
| `GOPHER_DISPLAY_WIDTH` | 70 | Menu display strings truncated to this |
| `GOPHER_DATE_FORMAT` | `Y-m-d H:i` | Date shown against each entry |
| `GOPHER_TEXT_CRLF` | `true` | Line endings in generated text files |

Guest book, same file:

| Constant | Default | Notes |
| --- | --- | --- |
| `GUESTBOOK_ENABLED` | `true` | `false` drops the links and script at the next publish |
| `GUESTBOOK_DIR` | `/var/lib/blog103-guestbook` | Holds `guestbook.sqlite`; must be writable by both users (see below) |
| `GUESTBOOK_KEY_FILE` | `/var/lib/blog103-guestbook-secret/key` | Stable sender-hash key, readable by both users and kept outside database backups |
| `GUESTBOOK_PHP_BINARY` | `''` | PHP for the script's `#!` line. Empty means the first of `/usr/local/bin/php`, `/usr/bin/php` |
| `GUESTBOOK_SHOW` | 100 | Most recent entries shown |
| `GUESTBOOK_MAX_CHARS` | 255 | Longest entry, name and bar included |
| `GUESTBOOK_MAX_NAME_CHARS` | 40 | Longest name before the bar |
| `GUESTBOOK_MIN_GAP_SECONDS` | 60 | Between entries from one address |
| `GUESTBOOK_MAX_PER_ADDRESS` | 10 | Per address per day |
| `GUESTBOOK_MAX_PER_DAY` | 200 | From everyone together, per day |

## Data model

```
entries
  id           INTEGER PRIMARY KEY AUTOINCREMENT
  title        TEXT      nullable
  body         TEXT      nullable
  body_format  TEXT      NOT NULL, CHECK IN ('wrap', 'pre')
  visible      INTEGER   NOT NULL, CHECK IN (0, 1)     0 = draft, 1 = public
  pin          INTEGER   NOT NULL, CHECK 0..MAX_PIN   0 = dated list, above 0 = pinned
  created_at   TEXT      NOT NULL   UTC 'YYYY-MM-DD HH:MM:SS'
  updated_at   TEXT      NOT NULL   UTC, rewritten on every save

media
  id, filename (unique, generated), original_name, mime,
  kind CHECK IN ('image','audio','video'), bytes, uploaded_at

entry_media
  entry_id -> entries(id) ON DELETE CASCADE
  media_id -> media(id)   ON DELETE CASCADE
  position INTEGER CHECK (position BETWEEN 0 AND 3)
  PRIMARY KEY (entry_id, position)

entry_links
  entry_id -> entries(id) ON DELETE CASCADE
  position INTEGER CHECK (position BETWEEN 0 AND 3)
  url TEXT NOT NULL, label TEXT nullable
  PRIMARY KEY (entry_id, position)
```

Two things worth knowing about this shape:

**The four-slot limit is a database constraint, not just a form check.** The
primary key on `(entry_id, position)` plus `CHECK (position BETWEEN 0 AND 3)`
means nothing can write a fifth attachment, whatever calls the database.
`position` doubles as display order.

**Deleting a media file detaches it from entries automatically** through
`ON DELETE CASCADE`, and the entry survives. Deleting an entry does *not*
delete its files — they stay in the library for reuse. `PRAGMA foreign_keys`
is enabled per connection in `db()`; without that line SQLite ignores the
cascades entirely.

## Entry text

`body_format` records how the text should be rendered:

- `wrap` — plain text that gets re-wrapped, following the same rules as
  filling text in emacs. Leading and trailing whitespace on the whole field
  is trimmed.
  - Blank lines separate paragraphs. The lines within a paragraph are
    joined and re-wrapped, so text you wrapped by hand is fine.
  - A line starting with ```` ``` ```` opens a code block, which runs to the
    next line starting with ```` ``` ````, or to the end. The lines between
    are kept exactly as typed. Anything after the opening ```` ``` ````,
    such as `sh`, is ignored, and the fence lines are not shown to readers.

  ````
  The crontab entry is

  ```
  0 * * * * /usr/bin/perl blosxom.cgi -quiet=1
  ```

  Then, using the validator...
  ````

- `pre` — plain text, every space, tab and line break preserved. Nothing is
  trimmed.

In both modes CRLF and lone CR become LF, and other control characters are
removed. The title and link text are single lines: tabs and line breaks in
them become spaces. Text that is not valid UTF-8 is refused with an error
rather than saved.

The editor's textarea mirrors the choice: serif and soft-wrapped for `wrap`,
monospace with horizontal scrolling for `pre`, so you can see what the reader
gets while you type.

## Security notes

- Passwords go through `password_hash()` / `password_verify()`, and are
  rehashed on sign-in if PHP's default algorithm has moved on.
- Every state-changing action is a POST carrying a per-session CSRF token.
- Every query is a prepared statement.
- Upload types come from `finfo` reading the file's own bytes, never the
  browser's `Content-Type`. Stored filenames are generated
  (`YYYYMMDD-<random hex>.<ext>`), so a hostile original name can't influence
  the path.
- `uploads/.htaccess` refuses to execute anything as a script, as a second
  layer behind the type check. With `mod_headers` enabled (the Docker image
  enables it), it also sends `X-Content-Type-Options: nosniff` and
  `Content-Security-Policy: sandbox`. Uploads share the admin's origin, so
  this stops a browser from ever running a file from there as a page with
  your session.
- `data/author.auth` is created owner-only (mode 0600) from the first byte,
  through a temporary file and an atomic rename.
- Sessions are `HttpOnly`, `SameSite=Lax`, `Secure` when the request is HTTPS,
  and cookie-only. Strict mode is on, so the server ignores session ids it did
  not issue. On login the id is regenerated and the CSRF token is replaced.
- Eight failed sign-ins trigger a 15-minute lockout recorded in
  `data/login-throttle.json`. Each attempt is counted under a file lock
  *before* the password is checked, so parallel guesses cannot slip past the
  limit. If the throttle file cannot be read or written, sign-in fails
  instead of going unthrottled. The lockout applies to everyone, so someone
  guessing can keep you locked out too. A long password is the real defence.
- Uncaught errors are logged and the browser sees only a generic 500 page.
  `config.php` turns `display_errors` off for web requests, so paths and SQL
  never reach the page.

### Locking down the directories

`data/` holds your database and password hash. The generated `.htaccess`
denies web access, but **that file does nothing on nginx.** Either move the
directory outside the web root and repoint `DATA_DIR` in `config.php`:

```php
define('DATA_DIR', dirname(APP_ROOT) . '/blog-data');
```

or add the rule to your nginx server block:

```nginx
location ^~ /data/ { deny all; return 404; }
location ^~ /tools/ { deny all; return 404; }
location ^~ /tests/ { deny all; return 404; }

location ^~ /uploads/ {
    add_header X-Content-Type-Options nosniff always;
    add_header Content-Security-Policy sandbox always;
    location ~ \.(php|phtml|phar|cgi|pl|py)$ { deny all; return 404; }
}
```

Moving `data/` out of the web root is the better of the two. `uploads/` has to
stay reachable, since the public blog serves files from it.

## The gopher site

Press **Publish the site** on the Publish page (or the button on the entries
list). Every public entry is rendered into `GOPHER_DIR/current` as plain files that any
gopher server can hand out. Drafts, and any media attached only to drafts, stay
behind.

Set `GOPHER_HOST` and `GOPHER_PORT` before your first publish. They are written
into every menu line, and `localhost:70` will not serve anyone but you.

### The output tree

```
gopher/
  current -> releases/<token>     what the gopher server serves
  releases/<token>/
    gophermap            page 1          selector  /
    p2/gophermap         page 2          selector  /p2
    p3/gophermap         page 3          selector  /p3
    entries/0007.txt     entry bodies    selector  /entries/0007.txt
    entries/gophermap    a menu, so servers do not auto-list the directory
    media/<file>         attachments     selector  /media/<file>
    media/gophermap      likewise
```

Each entry appears in the menu as an information line carrying its creation
date and title, followed by its contents as links: attached media first in the
order you arranged the slots, then the text, then the external links.

```
i2026-08-28 07:15  Harbour notes, late August
I  harbour at dusk.png      /media/20260828-1f3a....png
s  halyards.wav             /media/20260828-9c02....wav
0  The tide was out for m...  /entries/0007.txt
h  Tide tables for the month  URL:https://example.org/tide-tables
```

An entry with no title of its own shows just its creation date, which then
serves as the title. Newest entries come first. Past
`GOPHER_ENTRIES_PER_PAGE` entries the menu gains next and previous links to
further menus.

### Pinned entries

Give an entry a **Pin** number above 0 in the editor and it moves out of the
dated list to the top of page 1, above the guest book links. Use it for an
"About this blog" entry, or one whose links point at friends' blogs and
your other sites. The highest number comes first. Entries with the same
number go newest first. A pinned entry with a title shows the title alone,
without its date. Pinned entries don't count towards
`GOPHER_ENTRIES_PER_PAGE`, and only public ones are shown. Set the pin back to
0 to return the entry to its place in the dated list.

```
iA gopher blog
i=============
i
iAbout this blog
0  This is a gopher blog about...
i
iFriends' holes
h  Somebody's phlog
i
1Read the guest book
7Sign the guest book (name|brief comment)
i
i2026-08-28 07:15  Harbour notes, late August
```

### Entry text

Every entry with a body gets a file under `entries/`, named for its id:

- **Preformatted** entries are written exactly as typed.
- **Auto-wrapped** entries are word-wrapped and laid out as numbered,
  box-drawn pages, 72 columns wide. Paragraphs are filled to 66 columns
  with the first line indented. Words longer than the limit are left whole
  rather than split, so a long URL stays clickable. Code blocks get a blank
  line above and below, and tabs are expanded to 8-column stops. A code
  line wider than 66 columns is broken, ending each broken part with `\`,
  so the box border stays aligned.

The menu line for a text file shows the first `GOPHER_LINK_PREVIEW_CHARS`
characters of the file, with whitespace flattened to fit on one line.

### Item types

| Content | Type | Notes |
| --- | --- | --- |
| Menu | `1` | Pages and directory menus |
| Entry text | `0` | |
| Image | `I`, or `g` for GIF | |
| Sound | `s` | |
| Video | `;` | Conventional rather than in RFC 1436; clients that don't know it still offer a download |
| Web link | `h` with a `URL:` selector | The usual way to put a web link in a gopher menu |
| Gopher link | The type in its address | `gopher://host/1/path` becomes a type `1` item on that host |
| Heading and spacing | `i` | Not in RFC 1436 either, but universally supported |

Change `GOPHER_MEDIA_TYPES` in `config.php` if you would rather serve media as
plain binary (`9`), which every client understands.

### Serving it

The renderer writes canonical RFC 1436 menus — four tab-separated fields per
line, CRLF endings, terminated by a lone period — with a `gophermap` file in
each directory. That is what **bucktooth**, **gophernicus** and **pygopherd**
expect, and they will serve the tree with no further configuration:

```
gophernicus -h your.host -p 70 -r /path/to/gopher/current
```

**geomyidae is the exception.** It reads its own `index.gph` format rather than
raw gophermaps, so point it at the tree only if you convert the menus first.

Because host and port are baked into every line, republish after changing
either one.

### How publishing behaves

Each publish rebuilds the site from scratch in a new
`GOPHER_DIR/releases/<token>/` directory. When the build succeeds, a fresh
symlink is renamed over `GOPHER_DIR/current`, which swaps the site in one
atomic step. Only then is the previous release deleted. A failure part way
through removes the half-built release and leaves the previous site
untouched and serving.

`GOPHER_DIR` itself is never renamed, so it can be a bind mount or Docker
volume. Publishes take turns through a lock on `data/publish.lock`, so a
double-click just publishes twice in a row. After each swap, every other
release directory is deleted, including any left behind by a publish that
crashed, but only directories whose names look like ones the renderer
generated. The `empty` placeholder and anything else you put in
`GOPHER_DIR` are left alone. Keep
handwritten phlog pages outside `releases/`, though, because `current`
only ever shows the generated tree.

### One gopher quirk worth knowing

A line containing nothing but a single period marks end of transmission. If one
appears inside an entry, some servers will truncate the file there. The
renderer does not alter your text, but it does warn you: the publish report
names any entry containing such a line. Add a space after the period, or use
two.

## The guest book

Page one of the gopher site gets two extra lines: **Read the guest book** and
**Sign the guest book**. Both point at `/cgi-bin/guestbook`, a small script
the publish button writes into the release. Gophernicus runs it for each
request.

Signing is a gopher search (item type 7). Whatever the visitor types becomes
the entry:

```
Hello from 1993!
Alice|Hello from 1993!
```

Text before the first `|` is the name; the rest is the message. With no bar,
or nothing before it, the entry is anonymous. An entry is refused, with the
reason shown at the top of the menu that comes back, if it

* is not valid UTF-8, or contains tabs, control or text-direction characters
* is longer than 255 characters (the name is limited to 40)
* has no message
* contains a web, gopher or mail address: `http://`, `gopher://`, `URL:`,
  `www.`, `name@host`, or a bare domain such as `cheap-pills.com`. Ordinary
  text like "e.g." or "version 3.1" gets through
* repeats one of the last 100 entries
* comes from an address that signed in the last minute, or already 10 times
  today, or arrives after 200 entries today from everyone together

Deleting entries does not reset these rate limits; signing events are kept
separately until their rate-limit windows expire.

Accepted entries are stored as typed. **Swear words are masked when the page
is drawn**, keeping the first letter (`f***`). The filter catches common
disguises (`sh1t`, `$hit`, `f*ck`, `fuuuck`), and matches whole words, so
Scunthorpe, assessment and cockpit are left alone. Spaced-out (`f u c k`) and
punctuated (`fu!ck`) spellings get through. The list is
`GUESTBOOK_BLOCKED_WORDS` near the top of `guestbook.php`: `word` matches the
whole word, `word*` anything starting with it, `*word*` anything containing
it. Because filtering happens on display, edits to the list apply to old
entries too.

**Moderation** is the *Guest book* page in the admin. It lists the latest 300
entries, with a delete button on each, and a button to delete everything from
one sender. Visitors' addresses are never stored, only a short keyed hash of
them, which is enough to group entries by sender and enforce the limits.

### Why a separate database

The gopher server runs as its own user (`_gophernicus` on Debian), facing
the internet. Letting it write `blog.sqlite` would mean giving it write access
to `data/`, which also holds the login credentials. So the guest book lives
in `/var/lib/blog103-guestbook/guestbook.sqlite`, and that directory is the only thing
both users can write. The script loads only the settings and the guest book
code; it never opens the blog database or the credentials.
Keep `GUESTBOOK_DIR` outside every HTTP document root and do not expose it
through an alias. A `.htaccess` in a directory writable by the gopher server
cannot protect it from a compromised gopher process.

### Setting it up

Docker does all of this for you. On your own server, with Apache as
`www-data`:

```bash
groupadd --system guestbook
usermod -aG guestbook www-data
usermod -aG guestbook _gophernicus
mkdir -p /var/lib/blog103-guestbook
chown www-data:guestbook /var/lib/blog103-guestbook
chmod 2770 /var/lib/blog103-guestbook
install -d -o root -g guestbook -m 750 /var/lib/blog103-guestbook-secret
if [ ! -e /var/lib/blog103-guestbook-secret/key ]; then
    (umask 077; php -r 'echo bin2hex(random_bytes(32));' > /var/lib/blog103-guestbook-secret/key)
fi
chown root:guestbook /var/lib/blog103-guestbook-secret/key
chmod 640 /var/lib/blog103-guestbook-secret/key
```

Docker creates this key on first startup; keep its separate named volume
across container replacements. Back up the key separately from the database
and restrict access to it. Losing or changing it breaks sender grouping and
per-sender rate limits for existing entries. On upgrade, the database's old
unkeyed sender tags are converted to keyed tags, preserving sender grouping
and rate limits. Older database backups still contain the unkeyed tags. To
remove remnants of previously deleted records from the live database, stop
both servers after the first upgrade request, then run
`sqlite3 /var/lib/blog103-guestbook/guestbook.sqlite 'VACUUM;'`.

The setgid bit keeps new files in the `guestbook` group, and the app creates
the database group-writable. Then restart Apache and the gopher server so
they pick up the new group. Under xinetd, add `groups = yes` to the gopher
service, or gophernicus runs without its supplementary groups. Don't run
gophernicus with `-nx`, which turns off scripts. If you serve the site under
a `GOPHER_SELECTOR_BASE`, nothing else changes: gophernicus runs any
executable under a `cgi-bin/` directory.

If upgrading from the old `data/guestbook` location, stop both servers, move
its contents to `GUESTBOOK_DIR` (the `blog103-guestbook` volume in Docker), and
remove the old shared directory before restarting.

If something goes wrong, visitors see a "not working right now" notice, and
the details go to `/var/lib/blog103-guestbook/errors.log` (or syslog, if that file can't
be written). Until the directory exists, the menu says the guest book is
not set up yet. Republish after moving PHP or the blog: the script's path to
both is written in at publish time.

## Tests

Every push and pull request runs `.github/workflows/checks.yml` on GitHub's
Ubuntu runner. It installs the blog as described above, with Apache,
gophernicus and xinetd from Ubuntu's packages, and then uses it:

| Script | What it checks |
| --- | --- |
| `tests/guestbook.php` | The guest book's rules, swear filter and rate limits |
| `tests/port.php` | Import and export, on a scratch copy of the app |
| `tests/site/install.sh` | Not a test: sets up the site that the ones below use |
| `tests/site/content.php` | Adding entries, media and links straight to the database |
| `tests/site/web.php` | Signing in, creating, editing and deleting entries, uploading, publishing |
| `tests/site/gopher.php` | The published site as served: menus, item types, articles, files |
| `tests/site/guestbook.php` | Signing and reading the guest book over gopher, and deleting an entry |

The first two run anywhere with `php tests/<name>.php`. The `tests/site`
scripts add and delete entries, so they need a fresh, disposable machine or
container; the workflow shows the order to run them in.

When that passes for a push to `master`, `.github/workflows/container.yml` tests
the Docker image and publishes it:

| Script | What it does |
| --- | --- |
| `tests/docker/start.sh` | Runs the `docker` commands from this file's Docker section |
| `tests/docker/image.sh` | Checks that the image has the app's files, and no tests or leftovers |
| `tests/docker/smoke.php` | Writes, publishes and reads an entry, signs the guest book; repeated after replacing the container |
| `tests/docker/tag.sh` | Finds the tag to publish under |

A new kind of file in the app directory has to be added to the list in
`tests/docker/image.sh`, or to `.dockerignore`.

## Import and export

`export.php` writes every entry and media file out as ordinary files you can
read and edit in any text editor. `import.php` reads the same format back in.

```bash
php export.php DIR                       # DIR must be new or empty
php import.php --dry-run PATH...         # check everything, write nothing
php import.php PATH...
```

Each `PATH` given to `import.php` is either an export-style directory or a
single entry `.txt` file, and you can give several at once.

Like `setup.php`, both run from the command line only, as the user that owns
`data/` and `uploads/`, and refuse to run as anyone else. On a server that is
usually `sudo -u www-data php …`. In Docker, run them with
`docker exec -u www-data` and move files in or out with `docker cp`.

They cover three jobs.

### Bringing in old blogs

Write or reuse a converter that turns the old blog into export-style
directories (see [Converters](#converters)). Check each one, then import
them, in one go or one at a time:

```bash
php tools/blosxom2port.php ~/old/blosxom /tmp/from-blosxom
php import.php --dry-run /tmp/from-blosxom /tmp/from-wordpress
php import.php /tmp/from-blosxom /tmp/from-wordpress
```

`--dry-run` lists every problem with its file and line number. Fix the
converter or the files by hand, and run it again until it is clean. Importing
the same directory twice does no harm, because entries and media already
present are skipped. Afterwards, press **Publish the site**.

### A hand-written entry

Write the entry in any editor, following [Entry files](#entry-files). Put
any media it uses in the same directory, then import that one file:

```
~/drafts/rain.txt
~/drafts/rain.wav          named on a "Media: rain.wav" line
~/drafts/rain.wav.meta     optional
```

```bash
php import.php ~/drafts/rain.txt
```

Only the media the entry names are imported, not everything else in the
directory. A `Media:` line can also name a file that is already in the
library, using the stored name shown in an export, such as
`Media: 20260828-1f3a….png`. Without `Visible: yes`, the entry arrives as a
draft, ready to check in the browser and publish.

### Weekly backups

Export to a new, dated directory each time. The export is written into a
temporary `DIR.partial-…` directory and renamed to `DIR` only once it is
complete. So a backup directory that exists is always a whole one: a crash or
a full disk never leaves a half-written backup that looks fine. The exit
status is non-zero if anything went wrong, and cron mails the output.

```cron
# Sundays at 03:17, as the web server user (crontab -u www-data -e)
17 3 * * 0  php /var/www/html/export.php /backups/blog-$(date +\%F)
```

With Docker, run it from the host's crontab and copy the result out:

```cron
17 3 * * 0  docker exec -u www-data blog103 php /var/www/html/export.php /tmp/blog-$(date +\%F) && docker cp blog103:/tmp/blog-$(date +\%F) /backups/ && docker exec blog103 rm -rf /tmp/blog-$(date +\%F)
```

Notes:

- Every export is a full copy, media included. Prune old ones yourself,
  for example `find /backups -maxdepth 1 -name 'blog-*' -mtime +90 -exec rm -rf {} +`.
- A `blog-….partial-…` directory left behind means an export was killed part
  way through. Delete it.
- A library file missing from `uploads/` produces a warning and a non-zero
  exit, but the rest of the backup is still kept.
- To test a backup, import it into a scratch install, or run
  `php import.php --dry-run` on it against the live blog. That parses every
  file and should report everything as "already present".
- A restore imports the backup into a fresh install. The content comes back
  exactly, but entries get new ids, so gopher selectors such as
  `/entries/0007.txt` may change. Backups do not include the login
  credentials (run `setup.php` again) or the settings in `config.php`.

### The directory

```
entries/2026/2026-08-28-0007.txt          one file per entry, drafts included
media/2026/20260828-1f3a....png           a media file, byte for byte
media/2026/20260828-1f3a....png.meta      optional notes about it
```

Export names entry files after their date and id, and sorts files into a
subdirectory for each year: the year an entry was created, or a media file
was uploaded. This keeps directories small enough to browse on sites such as
GitHub, which lists at most 1,000 files in one directory.

Import ignores subdirectories' names. It reads the files in `entries/` and
`media/` and in every subdirectory below them as if they were all in one
directory, so sort them however you like, or not at all. `Media:` lines still
give just a file name. Two different media files with the same name are an
error, wherever they are, and so is a subdirectory that is a link or that
cannot be read. Hidden subdirectories are ignored.

When importing a directory, every `.txt` file in `entries/` is read, whatever
it is called, and every file in `media/` goes into the library, whether an
entry uses it or not. Hidden files such as `.DS_Store` are ignored. Anything else is
reported as an error.

### Entry files

Header lines, a blank line, then the text exactly as written:

```
Title: Harbour notes, late August
Created: 2026-08-28 07:15:00 -07:00
Format: wrap
Visible: yes
Pin: 5
Media: harbour.png
Media: halyards.wav
Link: https://example.org/tide-tables Tide tables for the month

The tide was out for most of the afternoon...
```

| Field | Required | Value |
| --- | --- | --- |
| `Title` | no | One line. Leave it out for an untitled entry |
| `Created` | yes | `2026-08-28`, `2026-08-28 07:15`, or with seconds and an offset: `2026-08-28 07:15:00 -07:00`, `2026-08-28T14:15:00Z`. With no offset the time is in `APP_TIMEZONE`; with no time it is midnight |
| `Format` | no | `wrap` (the default) or `pre`; see [Entry text](#entry-text) |
| `Visible` | no | `yes` or `no` (the default, so imports arrive as drafts unless they say otherwise) |
| `Pin` | no | `0` (the default, not pinned) up to `MAX_PIN`; see [Pinned entries](#pinned-entries). Export writes it only for pinned entries |
| `Media` | no | A file name: in `media/` or a subdirectory of it for a directory import, beside the `.txt` file for a single-file import, or else the stored name of a file already in the library. No directory parts. Up to four lines, in display order |
| `Link` | no | An address, then optionally a space and the link text. Up to four lines |

- Field names are not case-sensitive, and lines starting with `#` are
  comments.
- Everything after the first blank line is the text. Export ends the file
  with one newline after the text, and import removes exactly one, so
  preformatted text survives a round trip byte for byte.
- Files must be UTF-8. CRLF line endings and a byte-order mark are fine.
- The same rules as the editor apply: length limits, control characters
  removed, wrapped text trimmed, and only web and gopher addresses accepted for links.

### Media metadata files

`<file>.meta` describes the media file of the same name, and normally sits
next to it. Both fields are optional, and so is the whole file:

```
# image/png, 1.2 MB, attached to entries 7, 9
Original-Name: harbour at dusk.png
Uploaded: 2026-08-28 07:15:00 -07:00
```

`Original-Name` is the name shown in the library. It defaults to the media
file's own name. `Uploaded` defaults to the time of the import. The type, kind
and size always come from the file's bytes, exactly as for an upload, with the
same type whitelist and size limit. Export adds the `#` comment for your
benefit, and import ignores it.

### What import does

1. **Checks everything first.** Every file is parsed and validated, and every
   `Media:` line must name a file that exists. If anything is wrong, it
   lists every problem with its file and line number, then stops without
   writing anything.
2. **Adds, never changes.** Existing entries and media are never modified or
   deleted. Each imported entry gets a new id. Stored media files get new
   generated names, just as uploads do.
3. **Skips what is already there.** A media file whose bytes match a file
   already in the library reuses that file; its `.meta` is ignored. An entry
   with the same `Created` time, title and text as an existing one is
   skipped. So importing the same directory twice is harmless, but importing
   an *edited* export adds the edited entries alongside the originals.
4. **All or nothing.** Everything is written in one database transaction. If
   anything fails part way, the transaction is rolled back and any media
   files already copied are deleted.

Imported entries appear on the gopher site after the next publish.

### Converters

Converters live in `tools/`. They only read the old blog and write an
export-style directory. They never touch the blog itself, so they can run as
any user, on any machine with PHP; only `import.php` changes the blog.
`tools/.htaccess` keeps the directory off the web, and each script also
refuses to run over HTTP.

- **`tools/blosxom2port.php SRC_DIR OUT_DIR`** converts a
  [blosxom](https://blosxom.sourceforge.net/) data directory. Line 1 of each
  post is the title and the rest is HTML. Paragraphs become filled text,
  `<pre>` becomes a ```` ``` ```` code block, links become `Link:` lines,
  and `<video>`/`<audio>` become attachments when the file is in `SRC_DIR`.
  Blosxom dated posts by file modification time, which copies lose, so the
  `YYYY_MM_DD_` file name prefix is used, at 12:00 local time. The comment
  at the top of the script lists every rule.

To write a converter for another old blog, copy this one. The job is always
the same: one `entries/*.txt` file per post, with the media files beside
them in `media/`.

## Reading the entries yourself

If you also want an HTML blog, the queries are in `db.php`:

```php
$stmt = db()->query(
    'SELECT * FROM entries WHERE visible = 1 ORDER BY created_at DESC LIMIT 20'
);

$entry = entry_find($id);
if ($entry === null || (int) $entry['visible'] !== 1) {
    http_response_code(404);
    exit;
}
$media = entry_media($id);   // position => media row
$links = entry_links($id);   // position => ['url' => ..., 'label' => ...]
```

The body must respect `body_format`:

```php
if ($entry['body_format'] === 'pre') {
    echo '<pre>' . h($entry['body']) . '</pre>';
} else {
    echo '<p>' . nl2br(h($entry['body'])) . '</p>';
}
```

Escape first, then `nl2br` — the other order lets the `<br>` tags get escaped.
