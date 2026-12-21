"""Authenticated, fixed-purpose SSH bridge for a reviewed WordPress migration."""
import base64
import hashlib
import hmac
import io
import json
import os
from pathlib import Path
import shlex
import socket
import stat
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import paramiko

APP_ROOT = Path(__file__).resolve().parent
PLAN_SHA256 = '2a2edd685a7044bb5268101d3d55a9118a83c6d1f1eead865a2d94ecbfba1b6b'
MAX_BODY = 8 * 1024 * 1024
OPERATIONS = {'status', 'preflight', 'apply', 'reconcile-status', 'reconcile-preflight', 'reconcile-apply', 'url-scan'}
VB_SHA256 = 'af25e220dd52b87f15a1ca0404c6f11fa6dbaacb0dd1c1fe47c9e67937aad87f'
VB_OPERATIONS = {'vb-status','vb-run'}
EDITORIAL_SHA256 = 'e6e3189d8a0cfef7ec87ab14db1c6b8804a3433333b101ed3a8ed8b2b0b18097'
EDITORIAL_OPERATIONS = {'editorial-status','editorial-preflight','metadata-apply','editorial-render-before','editorial-release','editorial-render-after','editorial-finalise'}
RECONCILE_SHA256 = 'a4286cf78bc07d3daef41defc25009153bd68b0672de558c6dbe0b07621e5db8'
JOB_DIRECTORY = '.ibf-url-migration-20261221'
JOB_LOCK = threading.Lock()


def setting(name):
    value = os.environ.get(name, '')
    if not value:
        raise RuntimeError('Missing required configuration: ' + name)
    return value


def host_fingerprint(key):
    return 'SHA256:' + base64.b64encode(hashlib.sha256(key.asbytes()).digest()).decode().rstrip('=')


def probe():
    host = setting('IBF_SSH_HOST')
    port = int(os.environ.get('IBF_SSH_PORT', '18765'))
    sock = socket.create_connection((host, port), timeout=10)
    transport = paramiko.Transport(sock)
    try:
        transport.start_client(timeout=10)
        key = transport.get_remote_server_key()
        return {'reachable': True, 'host_fingerprint': host_fingerprint(key),
                'host_public_key': key.get_name() + ' ' + key.get_base64(),
                'authenticated': False}
    finally:
        transport.close()
        sock.close()


class PinnedHostPolicy(paramiko.MissingHostKeyPolicy):
    def missing_host_key(self, client, hostname, key):
        if not hmac.compare_digest(host_fingerprint(key), setting('IBF_SSH_HOST_FINGERPRINT')):
            raise paramiko.SSHException('Server host key does not match the configured fingerprint.')


def connect():
    private_key = paramiko.Ed25519Key.from_private_key(io.StringIO(setting('IBF_SSH_PRIVATE_KEY')))
    client = paramiko.SSHClient()
    client.set_missing_host_key_policy(PinnedHostPolicy())
    client.connect(setting('IBF_SSH_HOST'), port=int(os.environ.get('IBF_SSH_PORT', '18765')),
                   username=setting('IBF_SSH_USER'), pkey=private_key,
                   look_for_keys=False, allow_agent=False,
                   timeout=15, auth_timeout=15, banner_timeout=15)
    return client


def wp_arguments():
    return ['wp', '--path=' + setting('IBF_WP_PATH'), '--url=https://ibizaboatfinder.com',
            '--user=' + setting('IBF_WP_USER'), '--no-color']


def command(client, arguments):
    stdin, stdout, stderr = client.exec_command(shlex.join(arguments), timeout=90)
    stdin.close()
    output = stdout.read(4 * 1024 * 1024).decode('utf-8', 'replace')
    error = stderr.read(4096).decode('utf-8', 'replace')
    exit_code = stdout.channel.recv_exit_status()
    if exit_code:
        raise RuntimeError('Remote command failed: ' + (error or output)[-3000:])
    return output


def inspect():
    client = connect()
    try:
        home = command(client, wp_arguments() + ['option', 'get', 'home']).strip()
        if home.rstrip('/') != 'https://ibizaboatfinder.com':
            raise RuntimeError('The remote WordPress site does not match the approved site.')
        version = command(client, wp_arguments() + ['core', 'version']).strip()
        return {'authenticated': True, 'wordpress_home': home, 'wordpress_version': version}
    finally:
        client.close()


def remote_directory(sftp):
    home = sftp.normalize('.')
    directory = home.rstrip('/') + '/' + JOB_DIRECTORY
    try:
        metadata = sftp.lstat(directory)
        if not stat.S_ISDIR(metadata.st_mode) or stat.S_ISLNK(metadata.st_mode):
            raise RuntimeError('The job directory is not an ordinary directory.')
    except FileNotFoundError:
        sftp.mkdir(directory, mode=0o700)
    sftp.chmod(directory, 0o700)
    return directory


def put_reviewed_file(sftp, path, content):
    try:
        metadata = sftp.lstat(path)
        if not stat.S_ISREG(metadata.st_mode) or stat.S_ISLNK(metadata.st_mode):
            raise RuntimeError('Existing remote job file has an unexpected type.')
        with sftp.open(path, 'rb') as existing:
            if existing.read() != content:
                raise RuntimeError('Existing remote job file differs. Reconcile before replacing it.')
        return
    except FileNotFoundError:
        pass
    temporary = path + '.upload'
    with sftp.open(temporary, 'wb') as output:
        output.write(content)
    sftp.chmod(temporary, 0o600)
    sftp.rename(temporary, path)
    sftp.chmod(path, 0o600)


def stage(data):
    plan = data.get('plan')
    encoded = json.dumps(plan, ensure_ascii=False, separators=(',', ':')).encode()
    if not hmac.compare_digest(hashlib.sha256(encoded).hexdigest(), PLAN_SHA256):
        raise ValueError('The uploaded plan does not match the reviewed queue.')
    if plan.get('site_host') != 'ibizaboatfinder.com' or len(plan.get('steps', [])) != 1396:
        raise ValueError('Unexpected migration scope.')
    plan_php = ("<?php\nif (!defined('ABSPATH')) { exit; }\nreturn json_decode(base64_decode('" +
                base64.b64encode(encoded).decode() + "'), true);\n").encode()
    client = connect()
    try:
        with client.open_sftp() as sftp:
            directory = remote_directory(sftp)
            put_reviewed_file(sftp, directory + '/plan.php', plan_php)
            put_reviewed_file(sftp, directory + '/runner.php', (APP_ROOT / 'runner.php').read_bytes())
        return {'staged': True, 'queue_steps': 1396, 'plan_sha256': PLAN_SHA256}
    finally:
        client.close()


def stage_reconciliation(data):
    plan = data.get('plan')
    encoded = json.dumps(plan, ensure_ascii=False, separators=(',', ':')).encode()
    if not hmac.compare_digest(hashlib.sha256(encoded).hexdigest(), RECONCILE_SHA256):
        raise ValueError('Reconciliation scope does not match the reviewed field hashes and URL map.')
    if plan.get('site_host') != 'ibizaboatfinder.com' or len(plan.get('targets', [])) != 138:
        raise ValueError('Unexpected reconciliation scope.')
    plan_php = ("<?php\nif (!defined('ABSPATH')) { exit; }\nreturn json_decode(base64_decode('" +
                base64.b64encode(encoded).decode() + "'), true);\n").encode()
    client = connect()
    try:
        with client.open_sftp() as sftp:
            directory = remote_directory(sftp)
            put_reviewed_file(sftp, directory + '/reconcile-plan-v2.php', plan_php)
            put_reviewed_file(sftp, directory + '/reconcile-v2.php', (APP_ROOT / 'reconcile-v2.php').read_bytes())
        return {'staged': True, 'target_fields': 138, 'plan_sha256': RECONCILE_SHA256}
    finally:
        client.close()


def stage_editorial(data):
    plan = data.get('plan')
    encoded = json.dumps(plan, ensure_ascii=False, separators=(',', ':')).encode()
    if not hmac.compare_digest(hashlib.sha256(encoded).hexdigest(), EDITORIAL_SHA256):
        raise ValueError('Editorial scope does not match the reviewed whitelist and metadata.')
    if plan.get('site_host') != 'ibizaboatfinder.com' or len(plan.get('rows', [])) != 503:
        raise ValueError('Unexpected editorial scope.')
    plan_php = ("<?php\nif (!defined('ABSPATH')) { exit; }\nreturn json_decode(base64_decode('" +
                base64.b64encode(encoded).decode() + "'), true);\n").encode()
    client = connect()
    try:
        with client.open_sftp() as sftp:
            directory = remote_directory(sftp)
            put_reviewed_file(sftp, directory + '/editorial-plan-v3.php', plan_php)
            put_reviewed_file(sftp, directory + '/editorial-v3.php', (APP_ROOT / 'editorial-v3.php').read_bytes())
        return {'staged': True, 'reviewed_pages': 503, 'plan_sha256': EDITORIAL_SHA256}
    finally:
        client.close()


def stage_private_final(data):
    plan = data.get('plan')
    encoded = json.dumps(plan, ensure_ascii=False, separators=(',', ':')).encode()
    if not hmac.compare_digest(hashlib.sha256(encoded).hexdigest(), VB_SHA256):
        raise ValueError('Private final verification plan does not match the reviewed option digests.')
    if plan.get('site_host') != 'ibizaboatfinder.com' or len(plan.get('expected_after_native', {})) != 97:
        raise ValueError('Unexpected private verification scope.')
    plan_php = ("<?php\nif (!defined('ABSPATH')) { exit; }\nreturn json_decode(base64_decode('" +
                base64.b64encode(encoded).decode() + "'), true);\n").encode()
    client = connect()
    try:
        with client.open_sftp() as sftp:
            directory = remote_directory(sftp)
            put_reviewed_file(sftp, directory + '/veryboat-final-plan-v1.php', plan_php)
            put_reviewed_file(sftp, directory + '/veryboat-final-v1.php', (APP_ROOT / 'veryboat-final-v1.php').read_bytes())
        return {'staged': True, 'native_option_digests': 97, 'private_contents_transferred': False, 'plan_sha256': VB_SHA256}
    finally:
        client.close()


def run_operation(operation):
    if operation not in OPERATIONS | EDITORIAL_OPERATIONS | VB_OPERATIONS:
        raise ValueError('Unsupported operation.')
    client = connect()
    try:
        with client.open_sftp() as sftp:
            directory = remote_directory(sftp)
        filename = '/veryboat-final-v1.php' if operation in VB_OPERATIONS else ('/editorial-v3.php' if operation in EDITORIAL_OPERATIONS else ('/reconcile-v2.php' if operation.startswith('reconcile-') or operation == 'url-scan' else '/runner.php'))
        output = command(client, wp_arguments() + ['eval-file', directory + filename, operation])
        lines = [line for line in output.splitlines() if line.startswith('{')]
        if not lines:
            raise RuntimeError('No structured runner receipt was returned. Reconcile before retrying.')
        result = json.loads(lines[-1])
        if not result.get('success'):
            raise RuntimeError(result.get('message', 'The runner stopped for review.'))
        return result
    finally:
        client.close()


class Handler(BaseHTTPRequestHandler):
    def reply(self, status, value):
        body = json.dumps(value, ensure_ascii=False).encode()
        self.send_response(status)
        self.send_header('Content-Type', 'application/json; charset=utf-8')
        self.send_header('Content-Length', str(len(body)))
        self.send_header('Cache-Control', 'no-store')
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        self.reply(200 if self.path == '/healthz' else 404,
                   {'status': 'ready', 'service': 'ibf-migration-runner'} if self.path == '/healthz' else {'error': 'Not found'})

    def do_POST(self):
        token = os.environ.get('IBF_RUNNER_TOKEN', '')
        supplied = self.headers.get('Authorization', '')
        if len(token) < 32 or not hmac.compare_digest(supplied, 'Bearer ' + token):
            self.reply(403, {'error': 'Not authorised'})
            return
        if self.path not in {'/vb-stage', *('/' + operation for operation in VB_OPERATIONS), '/editorial-stage', *('/' + operation for operation in EDITORIAL_OPERATIONS), '/probe', '/inspect', '/stage', '/status', '/preflight', '/apply', '/reconcile-stage', '/reconcile-status', '/reconcile-preflight', '/reconcile-apply', '/url-scan'}:
            self.reply(404, {'error': 'Not found'})
            return
        if not JOB_LOCK.acquire(blocking=False):
            self.reply(409, {'error': 'Another operation is active; check its outcome before retrying.'})
            return
        try:
            length = int(self.headers.get('Content-Length', '0'))
            if not 0 <= length <= MAX_BODY:
                raise ValueError('Request size exceeds the allowed limit.')
            data = json.loads(self.rfile.read(length) or b'{}')
            if self.path == '/probe':
                result = probe()
            elif self.path == '/inspect':
                result = inspect()
            elif self.path == '/stage':
                result = stage(data)
            elif self.path == '/reconcile-stage':
                result = stage_reconciliation(data)
            elif self.path == '/editorial-stage':
                result = stage_editorial(data)
            elif self.path == '/vb-stage':
                result = stage_private_final(data)
            else:
                result = run_operation(self.path.lstrip('/'))
            self.reply(200, result)
        except Exception as error:
            self.reply(409, {'error': str(error)[:3500]})
        finally:
            JOB_LOCK.release()


if __name__ == '__main__':
    if len(setting('IBF_RUNNER_TOKEN')) < 32:
        raise RuntimeError('A strong control token is required.')
    ThreadingHTTPServer(('0.0.0.0', int(os.environ.get('PORT', '10000'))), Handler).serve_forever()
