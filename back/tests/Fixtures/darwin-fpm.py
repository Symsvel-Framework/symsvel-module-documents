"""Darwin CI only. Private FPM socket, no web listener or project credentials."""
from pathlib import Path
import socket
import struct
import subprocess
import tempfile
import time


def record(kind, data=b''):
    return struct.pack('!BBHHBB', 1, kind, 1, len(data), 0, 0) + data


def length(n):
    return bytes([n]) if n < 128 else struct.pack('!I', n | 0x80000000)


def request(sock, script):
    payload = b''
    for key, value in {'SCRIPT_FILENAME': str(script), 'REQUEST_METHOD': 'GET',
                       'SCRIPT_NAME': '/probe.php', 'SERVER_PROTOCOL': 'HTTP/1.1',
                       'REDIRECT_STATUS': '200'}.items():
        value = value.encode()
        payload += length(len(key)) + length(len(value)) + key.encode() + value
    with socket.socket(socket.AF_UNIX) as client:
        client.settimeout(60)
        client.connect(str(sock))
        client.sendall(record(1, struct.pack('!HB5x', 1, 0)) +
                       record(4, payload) + record(4) + record(5))
        response = b''
        with client.makefile('rb') as stream:
            while True:
                version, kind, request_id, size, padding, _ = struct.unpack('!BBHHBB', stream.read(8))
                if version != 1 or request_id != 1:
                    raise ValueError('FastCGI')
                data = stream.read(size)
                stream.read(padding)
                if kind == 3:
                    break
                if kind == 6:
                    response += data
                if kind == 7 and data:
                    print(data.decode(errors='replace'))
        if response.partition(b'\r\n\r\n')[2].strip() != b'OK':
            raise RuntimeError(response[:1500])


if __name__ == '__main__':
    root = Path(__file__).resolve().parents[3]
    binary = Path(subprocess.check_output(['php', '-r', 'echo PHP_BINDIR;'], text=True)).parent / 'sbin/php-fpm'
    with tempfile.TemporaryDirectory(dir='/tmp') as tmp:
        base = Path(tmp).resolve()
        sock = base / 'f.sock'
        config = base / 'f.conf'
        config.write_text(f"""[global]
error_log = {base}/error.log
[qa]
listen = {sock}
listen.mode = 0600
pm = static
pm.max_children = 1
clear_env = yes
catch_workers_output = yes
""")
        script = base / 'probe.php'
        script.write_text("""<?php
if (PHP_SAPI !== 'fpm-fcgi') exit(1);
require '%s/vendor/autoload.php';
require_once '%s/back/tests/Unit/LocalImageProfileTest.php';
(new \\SymSvel\\Module\\Documents\\Tests\\Unit\\LocalImageProfileTest('testRealGalleryAndCover'))->testRealGalleryAndCover();
echo 'OK';
""" % (root, root))
        with subprocess.Popen([binary, '-F', '-y', config], cwd=base) as process:
            try:
                for _ in range(100):
                    if sock.exists() or process.poll() is not None:
                        break
                    time.sleep(0.1)
                for _ in range(2):
                    request(sock, script)
            finally:
                if process.poll() is None:
                    process.terminate()
                    try:
                        process.wait(timeout=5)
                    except subprocess.TimeoutExpired:
                        process.kill()
                if (base / 'error.log').exists():
                    print((base / 'error.log').read_text()[-1600:])
