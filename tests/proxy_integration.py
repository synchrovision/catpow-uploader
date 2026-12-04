"""Run with python3 tests/proxy_integration.py; PHP curl is required.
All listeners bind to loopback. No real credentials or external servers are used.
"""
import base64
import json
import os
from pathlib import Path
import posixpath
import select
import shutil
import socket
import socketserver
import subprocess
import tempfile
import threading
import time

REPO = Path(__file__).resolve().parents[1]
files = {}
dirs = {'/', '/home', '/home/root', '/absolute'}
tunnels = []
commands = []


class Server(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True


class FTP(socketserver.StreamRequestHandler):
    def handle(self):
        cwd = '/home'
        passive = None
        def reply(text):
            self.wfile.write((text + '\r\n').encode())
        reply('220 Test FTP')
        try:
            for line in self.rfile:
                command, _, arg = line.decode().rstrip('\r\n').partition(' ')
                commands.append((command, arg))
                path = posixpath.normpath(posixpath.join(cwd, arg))
                if command == 'USER': reply('331 Password')
                elif command == 'PASS': reply('230 Logged in')
                elif command == 'PWD': reply(f'257 "{cwd}"')
                elif command == 'SYST': reply('215 UNIX Type: L8')
                elif command in ('TYPE', 'OPTS'): reply('200 OK')
                elif command == 'CWD':
                    if path in dirs:
                        cwd = path
                        reply('250 Directory changed')
                    else: reply('550 No directory')
                elif command == 'MKD':
                    dirs.add(path)
                    reply('257 Created')
                elif command == 'SIZE':
                    reply(f'213 {len(files[path])}' if path in files else '550 No file')
                elif command == 'MDTM': reply('213 20260101000000')
                elif command in ('EPSV', 'PASV'):
                    passive = socket.socket()
                    passive.bind(('127.0.0.1', 0))
                    passive.listen()
                    passive.settimeout(5)
                    port = passive.getsockname()[1]
                    if command == 'EPSV':
                        reply(f'229 Entering Extended Passive Mode (|||{port}|)')
                    else:
                        reply(f'227 Entering Passive Mode (127,0,0,1,{port // 256},{port % 256})')
                elif command in ('STOR', 'RETR', 'MLSD', 'LIST'):
                    if command == 'RETR' and path not in files:
                        reply('550 Missing file')
                        continue
                    reply('150 Data connection')
                    data, _ = passive.accept()
                    with data:
                        if command == 'STOR':
                            chunks = []
                            while chunk := data.recv(8192): chunks.append(chunk)
                            files[path] = b''.join(chunks)
                        elif command == 'RETR': data.sendall(files[path])
                        else:
                            rows = []
                            for name in sorted(dirs | files.keys()):
                                if name != path and posixpath.dirname(name) == path:
                                    kind = 'file' if name in files else 'dir'
                                    rows.append(f'type={kind}; {posixpath.basename(name)}\r\n')
                            data.sendall(''.join(rows).encode())
                    passive.close()
                    passive = None
                    reply('226 Complete')
                elif command == 'DELE':
                    if path in files:
                        del files[path]
                        reply('250 Deleted')
                    else: reply('550 No file')
                elif command == 'RMD':
                    if path in dirs and not any(name.startswith(path + '/') for name in dirs | files.keys()):
                        dirs.remove(path)
                        reply('250 Removed')
                    else: reply('550 Cannot remove directory')
                elif command == 'QUIT':
                    reply('221 Bye')
                    break
                else: reply('502 Not implemented')
        finally:
            if passive: passive.close()


class Proxy(socketserver.StreamRequestHandler):
    def handle(self):
        request = self.rfile.readline().decode().strip()
        headers = {}
        while line := self.rfile.readline():
            if line == b'\r\n': break
            key, value = line.decode().split(':', 1)
            headers[key.lower()] = value.strip()
        expected = 'Basic ' + base64.b64encode(b'proxy-user:proxy-password').decode()
        if self.server.auth and headers.get('proxy-authorization') != expected:
            self.wfile.write(b'HTTP/1.1 407 Proxy Authentication Required\r\nContent-Length: 0\r\n\r\n')
            return
        method, target, _ = request.split()
        assert method == 'CONNECT', request
        tunnels.append(target)
        host, port = target.rsplit(':', 1)
        if host == 'malformed.invalid':
            self.wfile.write(b'NOT HTTP\r\n\r\n')
            return
        if host == 'closed.invalid':
            self.wfile.write(b'HTTP/1.1 200')
            return
        if host == 'timeout.invalid':
            time.sleep(3)
            return
        if host == 'ssh.invalid':
            self.wfile.write(b'HTTP/1.1 200 Connection established\r\nX-Test: yes\r\n\r\nSSH-2.0-test\r\n')
            self.connection.settimeout(2)
            try: self.rfile.readline()
            except TimeoutError: pass
            return
        assert host == 'ftp.invalid', target
        with socket.create_connection(('127.0.0.1', int(port)), timeout=5) as upstream:
            self.wfile.write(b'HTTP/1.1 200 Connection established\r\n\r\n')
            while True:
                ready, _, _ = select.select([self.connection, upstream], [], [], 5)
                if not ready: return
                for source in ready:
                    data = source.recv(8192)
                    if not data: return
                    (upstream if source is self.connection else self.connection).sendall(data)


def start(handler):
    server = Server(('127.0.0.1', 0), handler)
    server.auth = True
    threading.Thread(target=server.serve_forever, daemon=True).start()
    return server


with tempfile.TemporaryDirectory(prefix='uploader-proxy-') as tmp:
    workspace = Path(tmp)
    inc = workspace / 'app' / 'inc'
    inc.mkdir(parents=True)
    shutil.copy(REPO / 'inc/functions.php', inc / 'functions.php')
    for name in ('vendor', 'proxy.php'):
        (inc / name).symlink_to(REPO / 'inc' / name)
    (workspace / 'nested/deeper').mkdir(parents=True)
    ftp = start(FTP)
    proxy = start(Proxy)
    config = {
        'FTP_HOST': 'ftp.invalid', 'FTP_PORT': str(ftp.server_address[1]),
        'FTP_USER': 'test', 'FTP_PASSWORD': 'test', 'FTP_SSL': 'off',
        'FTP_PROXY': f'http://127.0.0.1:{proxy.server_address[1]}',
        'FTP_PROXY_USER': 'proxy-user', 'FTP_PROXY_PASSWORD': 'proxy-password',
        'SFTP_HOST': 'ssh.invalid', 'SFTP_PROXY': f'http://127.0.0.1:{proxy.server_address[1]}',
        'SFTP_PROXY_USER': 'proxy-user', 'SFTP_PROXY_PASSWORD': 'proxy-password',
        'SFTP_PROXY_TIMEOUT': '2',
    }
    def run(mode, overrides=None):
        settings = config | (overrides or {})
        result = subprocess.run(['php', str(REPO / 'tests/proxy_client.php'),
                                 str(inc / 'functions.php'), json.dumps(settings), mode],
                                capture_output=True, text=True, timeout=20,
                                env=os.environ | {'NO_PROXY': '*', 'no_proxy': '*'})
        assert result.returncode == 0, result.stdout + result.stderr
        assert 'Warning' not in result.stdout + result.stderr, result.stdout + result.stderr
        print(result.stdout.strip())
    try:
        for root in ('root', '/absolute', '', '/'):
            target = posixpath.join(root if root.startswith('/') else posixpath.join('/home', root), 'nested')
            dirs.update({target, target + '/deeper/empty', target + '/.git'})
            files[target + '/.git/hidden'] = b'hidden'
            (workspace / 'nested/file #%.bin').write_bytes(b'\0binary\xff')
            (workspace / 'nested/deeper/text.txt').write_bytes(b'hello\r\n')
            run('ftp', {'FTP_ROOT_PATH': root})
            assert not files, f'Delete did not remove files: {files}'
            assert target not in dirs, f'Directory was not removed: {target}'
        target = '/home/root/nested'
        dirs.update({target, target + '/deeper', target + '/deeper/empty'})
        files[target + '/deeper/.hidden'] = b'hidden'
        files['/home/root/keep'] = b'keep'
        run('ftp_direct_delete', {'FTP_PROXY': '', 'FTP_HOST': '127.0.0.1', 'FTP_ROOT_PATH': 'root'})
        assert target not in dirs and files == {'/home/root/keep': b'keep'}
        del files['/home/root/keep']
        assert any(target != f'ftp.invalid:{ftp.server_address[1]}' for target in tunnels)
        assert ('TYPE', 'A') in commands and ('TYPE', 'I') in commands
        run('tunnel')
        run('sftp')
        run('reject', {'SFTP_PROXY_PASSWORD': 'wrong'})
        run('bad_response', {'SFTP_PROXY_TIMEOUT': '1'})
        before = len(commands)
        run('ftp_reject', {'FTP_PROXY_PASSWORD': 'wrong'})
        assert len(commands) == before, 'FTP connected after proxy rejection'
        run('invalid')
        run('active')
        run('failed_download')
        run('ftp_reject', {'FTP_SSL': 'on'})
        proxy.auth = False
        run('tunnel', {'SFTP_PROXY_USER': '', 'SFTP_PROXY_PASSWORD': ''})
        (workspace / 'nested/file #%.bin').write_bytes(b'\0binary\xff')
        (workspace / 'nested/deeper/text.txt').write_bytes(b'hello\r\n')
        run('ftp', {'FTP_PROXY_USER': '', 'FTP_PROXY_PASSWORD': ''})
        print('All proxy integration checks passed.')
    finally:
        ftp.shutdown()
        proxy.shutdown()
        ftp.server_close()
        proxy.server_close()
