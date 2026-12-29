"""Helpers for submitting real phpBB forms on the disposable forum."""
import re
import time
from urllib.parse import urljoin, urlsplit

from PIL import Image


def require(condition):
    if not condition:
        raise RuntimeError('Unexpected forum state during form submission')


def colour(path):
    with Image.open(path) as im:
        r, g, b = im.getpixel((5, 5))
    return max(zip((r, g, b), ('red', 'green', 'blue')))[1]


def choices(form, key):
    return form.xpath(f'.//select[@id="{key}"]/option/@value')


def confirm(f, doc, accept=True):
    form = next(x for x in doc.forms if x.xpath('.//input[@name="confirm"]'))
    name = 'confirm' if accept else 'cancel'
    value = form.xpath(f'.//input[@name="{name}"]/@value')[0]
    return f.submit(form, **{name: value})


def import_form(f):
    return f.acp('acpimport', 'import_images').get_element_by_id('acp_gallery')


def queue(f, form, files, username='admin', wait=True):
    require(set(files) <= set(choices(form, 'images')))
    values = {'images[]': files, 'username': username, 'users_pega': '1',
              'filename': 'filename', 'submit': 'Submit'}
    if wait:
        time.sleep(1.05)
    doc = f.visit(form.action, {**dict(form.form_values()), **values})
    refresh = doc.xpath('//meta[translate(@http-equiv,"REFSH","refsh")="refresh"]/@content')
    link = None
    if refresh:
        loc = urlsplit(urljoin(doc.base_url, re.split('url=', refresh[0], flags=re.I)[1].strip()))
        require(loc.path.endswith("/adm/index.php") and "import_schema=" in loc.query)
        link = "adm/index.php?" + loc.query
    return link, 'successfully created' in doc.text_content()


def personal(f, orphan):
    f.role(system=-2)
    f.login()
    url = 'ucp.php?i=-phpbbgallery-core-ucp-main_module&mode=manage_albums'
    form = next(x for x in f.visit(url).forms if 'initialise' in x.action)
    f.submit(form, submit=form.xpath('.//input[@name="submit"]/@value')[0])
    album = f.value('SELECT album_id FROM g_gallery_albums WHERE album_user_id=2')
    public, _ = f.photo(f.album(), 'Public')
    f.sql('UPDATE g_gallery_users SET user_images=1 WHERE user_id=2')
    f.config('num_images', 1)
    if orphan:
        f.photo(album, 'Unfinished', status=3)
    link = f.visit(url).xpath('//a[contains(@href,"action=delete")]/@href')[0]
    confirm(f, f.visit(link))
    require(f.value('SELECT COUNT(*) FROM g_gallery_albums WHERE album_id=?', album) == 0)
    count = f.value('SELECT user_images FROM g_gallery_users WHERE user_id=2')
    present = f.value('SELECT COUNT(*) FROM g_gallery_images WHERE image_id=?', public)
    return count, present


def new_contest(f, start):
    album = f.album('Contest', kind=2)
    cid = f.sql("""INSERT INTO g_gallery_contests
        (contest_album_id,contest_start,contest_rating,contest_end,contest_marked)
        VALUES(?,?,86400,172800,1)""", album, start).lastrowid
    f.sql('UPDATE g_gallery_albums SET album_contest=? WHERE album_id=?', cid, album)
    f.role(album)
    return album
