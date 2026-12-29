"""One disposable, local-only phpBB installation per group of checks."""
from contextlib import contextmanager
import io
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
from unittest import SkipTest
from urllib.error import HTTPError
from urllib.parse import urlencode, urljoin
from urllib.request import build_opener, HTTPCookieProcessor, ProxyHandler, Request

from lxml import html
from PIL import Image
from urllib3.filepost import encode_multipart_formdata

HOST = Path('/opt/phpbb')
SOURCE = Path('/opt/gallery')
MODULES = ('core', 'acpimport', 'acpcleanup', 'exif')
PHP = ['php', '-d', 'error_reporting=8191', '-d', 'memory_limit=512M']
ADMIN = 'Aa1' + secrets.token_hex(12)


@contextmanager
def denied_access(path, read=False):
    """Check that chmod is effective even when the runner has extra privileges."""
    mode = path.stat().st_mode
    try:
        path.chmod(0 if read else 0o555)
        if os.access(path, os.R_OK if read else os.W_OK):
            if os.environ.get('GALLERY_REQUIRE_PERMISSIONS') == '1':
                raise PermissionError('The CI runner must enforce chmod to verify permission errors.')
            raise SkipTest('chmod did not deny access. Run this case as an unprivileged user.')
        yield
    finally:
        if path.exists():
            path.chmod(mode)


def php(cwd, *args, check=True, timeout=60):
    return subprocess.run([*PHP, *args], cwd=cwd, timeout=timeout, check=check,
                          stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)


def extension(board, tests=False):
    target = board / 'ext/phpbbgallery'
    for name in (*MODULES, 'tests') if tests else MODULES:
        shutil.copytree(SOURCE / name, target / name)
    return target


def install(root):
    board = root / 'forum'
    shutil.copytree(HOST / 'phpBB', board, ignore=shutil.ignore_patterns('vendor'))
    (board / 'vendor').symlink_to(HOST / 'phpBB/vendor')
    config = (board / 'docs/install-config.sample.yml').read_text()
    config = re.sub(r'(?m)^        password: .*$', '        password: ' + ADMIN, config)
    config = config.replace('table_prefix: phpbb_', 'table_prefix: g_')
    config = config.replace("['phpbb/viglink']", '[]').replace('/tmp/phpbb.sqlite3', str(root / 'db.sqlite'))
    settings = root / 'install.yml'
    settings.write_text(config)
    for _ in range(3):
        php(board, 'install/phpbbcli.php', 'install', '-n', settings)
        if not (board / 'cache/install_lock').exists():
            break
    if not (root / 'db.sqlite').is_file() or not (board / 'config.php').exists() or (board / 'cache/install_lock').exists():
        raise RuntimeError('phpBB installation incomplete')
    (board / 'install').rename(root / 'installer')
    extension(board)
    for name in MODULES:
        php(board, 'bin/phpbbcli.php', 'extension:enable', '-n', 'phpbbgallery/' + name)
    with sqlite3.connect(root / 'db.sqlite') as db:
        active = db.execute("SELECT COUNT(*) FROM g_ext WHERE ext_active=1 AND ext_name LIKE 'phpbbgallery/%'").fetchone()[0]
        if active != len(MODULES):
            raise RuntimeError('Not all Gallery modules are active')
    return board


@contextmanager
def server(board, debug=False):
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        addr, port = sock.getsockname()
    host = f'{addr}:{port}'
    # Failure fixtures replace PHP files between requests on this disposable board.
    # The built-in web server can use OPcache even when opcache.enable_cli is off.
    args = [*PHP, '-d', 'opcache.enable=0']
    if debug:
        helper = board.parent / 'debug.php'
        helper.write_text("<?php define('DEBUG',true); define('PHPBB_ENVIRONMENT','development');")
        args += ['-d', 'auto_prepend_file=' + str(helper)]
    with tempfile.TemporaryFile() as logs:
        proc = subprocess.Popen([*args, '-S', host], cwd=board, stdout=logs, stderr=logs)
        try:
            for _ in range(80):
                if proc.poll() is not None:
                    raise RuntimeError('Server exited')
                try:
                    with socket.create_connection((addr, port), timeout=1):
                        break
                except OSError:
                    time.sleep(.05)
            else:
                raise TimeoutError('Server not ready')
            yield 'http://' + host + '/', logs
        finally:
            proc.terminate()
            proc.wait(timeout=10)


@contextmanager
def fresh(template, debug=False):
    with tempfile.TemporaryDirectory() as temp:
        root = Path(temp)
        board = root / 'forum'
        shutil.copytree(template, board, symlinks=True, ignore=lambda directory, names: {'production', 'development'} if Path(directory).name == 'cache' else set())
        shutil.copyfile(template.parent / 'db.sqlite', root / 'db.sqlite')
        conf = board / 'config.php'
        conf.write_text(conf.read_text().replace(str(template.parent), str(root)))
        if str(root / 'db.sqlite') not in conf.read_text():
            raise RuntimeError('Cannot isolate database')
        with server(board, debug) as (base, logs):
            site = Forum(board, base, logs)
            try:
                yield site
            finally:
                site.db.close()


def image(path, color='red', size=(90, 90), fmt='JPEG'):
    Image.new('RGB', size, color).save(path, fmt)


def jpeg(size=(480, 320), exif=False):
    data = io.BytesIO()
    meta = Image.Exif()
    if exif:
        meta[272] = 'TestLens'
        meta[34665] = {36867: '2023:05:16 12:00:00', 37385: 1}
    Image.new('RGB', size, 'orange').save(data, 'JPEG', exif=meta if exif else b'')
    return data.getvalue()


class Forum:
    def __init__(self, board, base, logs):
        self.board, self.base, self.logs = board, base, logs
        self.db = sqlite3.connect(board.parent / 'db.sqlite', isolation_level=None)
        self.source = board / 'files/phpbbgallery/core/source'
        self.inbox = board / 'files/phpbbgallery/import'
        self.cookies = HTTPCookieProcessor()
        self.http = build_opener(ProxyHandler({}), self.cookies)
        self.status = None

    def sql(self, query, *params):
        return self.db.execute(query, params)

    def value(self, query, *params):
        return self.sql(query, *params).fetchone()[0]

    def config(self, key, value):
        cur = self.sql('UPDATE g_config SET config_value=? WHERE config_name=?', str(value), 'phpbb_gallery_' + key)
        if cur.rowcount != 1:
            raise ValueError('Unknown setting ' + key)

    def purge(self):
        php(self.board, 'bin/phpbbcli.php', 'cache:purge', '-n')

    def album(self, name='Show', kind=1, parent=0, left=1, right=2):
        return self.sql("""INSERT INTO g_gallery_albums
            (album_name,album_type,album_user_id,album_status,left_id,right_id,parent_id,album_desc,album_parents)
            VALUES(?,?,0,0,?,?,?,'','')""", name, kind, left, right, parent).lastrowid

    def role(self, album=0, system=0):
        role = self.sql("""INSERT INTO g_gallery_roles
            (a_list,i_view,i_watermark,i_upload,i_edit,i_delete,i_approve,i_unlimited,m_edit,i_rate,c_read)
            VALUES(1,1,1,1,1,1,1,1,1,1,1)""").lastrowid
        self.sql("""INSERT INTO g_gallery_permissions (perm_role_id,perm_group_id,perm_system,perm_album_id)
            VALUES(?,5,?,?)""", role, system, album)
        self.sql("UPDATE g_gallery_users SET user_permissions='' WHERE user_id=2")

    def photo(self, album, name='Photo', author=2, username='admin', status=1):
        path = self.source / (name + '.jpg')
        image(path)
        key = self.sql("""INSERT INTO g_gallery_images (image_name,image_name_clean,image_filename,
            image_album_id,image_user_id,image_username,image_username_clean,image_time,image_status,
            image_desc,image_desc_uid,image_desc_bitfield) VALUES(?,?,?,?,?,?,?,?,?,'','','')""",
            name, name.lower(), path.name, album, author, username, username.lower(), int(time.time()), status).lastrowid
        self.sql("""UPDATE g_gallery_albums SET album_images=album_images+?,
            album_images_real=album_images_real+1 WHERE album_id=?""", int(status == 1), album)
        return key, path

    def request(self, path, data=None, headers=None):
        url = urljoin(self.base, path)
        if not url.startswith(self.base):
            raise ValueError('Off-board URL')
        try:
            response = self.http.open(Request(url, data=data, headers=headers or {}), timeout=20)
        except HTTPError as err:
            response = err
        self.status = response.status
        return response

    def visit(self, path, fields=None):
        data = urlencode(fields, doseq=True).encode() if fields is not None else None
        response = self.request(path, data)
        return html.fromstring(response.read() or b'<html><body></body></html>', base_url=response.geturl(), parser=html.HTMLParser(encoding='UTF-8'))

    def submit(self, form, **fields):
        # phpBB rejects a form token posted in the same second as its creation.
        time.sleep(1.05)
        return self.visit(form.action, {**dict(form.form_values()), **fields})

    def sid(self):
        return next(c.value for c in self.cookies.cookiejar if c.name.endswith('_sid'))

    def login(self, acp=False):
        self.purge()
        for admin in ([False, True] if acp else [False]):
            doc = self.visit('adm/index.php?sid=' + self.sid() if admin else 'ucp.php?mode=login')
            form = next(f for f in doc.forms if any(i.startswith('password') for i in f.fields))
            key = next(i for i in form.fields if i.startswith('password'))
            self.submit(form, username='admin', login='Login', **{key: ADMIN})
            if self.status != 200 or not self.value('SELECT count(*) FROM g_sessions WHERE session_user_id=2'):
                raise RuntimeError('Login failed')

    def acp(self, module, mode, extra=''):
        return self.visit(f'adm/index.php?i=-phpbbgallery-{module}-acp-' +
                          ('albums_module' if mode == 'manage' else 'main_module') +
                          f'&mode={mode}&sid={self.sid()}' + extra)

    def post_upload(self, form, photos, quick=False):
        fields = form.form_values()
        key = form.xpath('.//input[@type="file"]/@name')[0]
        fields.extend((key, (name, data, 'image/jpeg')) for name, data in photos)
        fields.append(('submit', 'Submit' if quick else 'Continue'))
        body, ct = encode_multipart_formdata(fields)
        headers = {'Content-Type': ct}
        if quick:
            headers['X-Requested-With'] = 'XMLHttpRequest'
        time.sleep(1.05)
        return self.request(form.action, body, headers)

    def upload(self, album, name, data, quick=False):
        doc = self.visit(f'app.php/gallery/album/{album}/upload')
        if not doc.xpath('//form[@id="postform"]'):
            return None, None
        form = doc.get_element_by_id('postform')
        response = self.post_upload(form, [(name, data)], quick)
        if quick:
            return form.fields.get('allow_comments'), json.load(response).get('files', [])
        doc = html.fromstring(response.read(), base_url=response.geturl())
        form = doc.get_element_by_id('postform')
        if form.fields.get('mode') != 'upload_edit':
            raise ValueError('Upload did not reach edit step')
        self.submit(form, submit='Submit')
        return self.status, None
