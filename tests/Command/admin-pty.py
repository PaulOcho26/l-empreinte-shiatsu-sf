import errno
import os
import pty
import select
import shutil
import signal
import subprocess
import sys
import tempfile
import termios
import time
from pathlib import Path

php, fixture, scenario = sys.argv[1:]
command = [php, fixture, 'app:create-admin']
password = b'  K@4vU[eN-yM2Uff71?  '

if scenario == 'redirected':
    result = subprocess.run(command, input=b'', capture_output=True, timeout=5)
    assert result.returncode == 2
    assert b'Mot de passe' not in result.stderr
    assert b'Persistence atteinte' not in result.stdout
    sys.exit(0)

if scenario == 'no-interaction':
    command.append('--no-interaction')
if scenario == 'no-pcntl':
    command[1:1] = ['-d', 'disable_functions=pcntl_signal,pcntl_signal_get_handler,pcntl_async_signals,pcntl_sigprocmask']
if scenario == 'no-signal-mask':
    command[1:1] = ['-d', 'disable_functions=pcntl_sigprocmask']
if scenario == 'no-proc-open':
    command[1:1] = ['-d', 'disable_functions=proc_open']

reject_before_prompt = {'no-interaction', 'no-pcntl', 'no-signal-mask', 'no-proc-open'}

fake_bin = None
if scenario == 'masking-ineffective':
    fake_bin = tempfile.TemporaryDirectory()
    fake_stty = Path(fake_bin.name, 'stty')
    real_stty = shutil.which('stty')
    fake_stty.write_text(f'#!/bin/sh\n[ "$1" = -echo ] && exit 0\nexec "{real_stty}" "$@"\n')
    fake_stty.chmod(0o700)

child, fd = pty.fork()
if child == 0:
    if scenario == 'masking-unavailable':
        os.environ['PATH'] = '/nonexistent'
    if fake_bin is not None:
        os.environ['PATH'] = fake_bin.name
    os.execv(php, command)

transcript = bytearray()


def read_chunk(deadline):
    remaining = max(0, deadline - time.monotonic())
    if not select.select([fd], [], [], remaining)[0]:
        raise AssertionError('The command did not complete its terminal interaction')
    try:
        return os.read(fd, 4096)
    except OSError as error:
        if error.errno == errno.EIO:
            return b''
        raise


def await_prompt(prompt):
    deadline = time.monotonic() + 5
    while prompt not in transcript:
        chunk = read_chunk(deadline)
        assert chunk, f'Terminal closed before {prompt!r}'
        transcript.extend(chunk)


def echo():
    return termios.tcgetattr(fd)[3] & (termios.ECHO | termios.ECHONL)


try:
    initial_echo = echo()
    assert initial_echo & termios.ECHO
    if scenario not in reject_before_prompt:
        await_prompt(b'Adresse e-mail')
        os.write(fd, b'admin@example.test\n')
        await_prompt('Prénom'.encode())
        os.write(fd, b'Admin\n')
        await_prompt(b'Nom')
        os.write(fd, b'Test\n')

        if scenario not in ('masking-unavailable', 'masking-ineffective'):
            await_prompt(b'Mot de passe : ')
            assert echo() == 0
            if scenario == 'interrupt':
                os.write(fd, b'\x03')
            elif scenario == 'eof':
                os.write(fd, b'\x04')
            else:
                os.write(fd, password + b'\n')
                await_prompt(b'Confirmez le mot de passe : ')
                assert echo() == 0
                os.write(fd, password + b'\n')

    deadline = time.monotonic() + 5
    while chunk := read_chunk(deadline):
        transcript.extend(chunk)
    _, status = os.waitpid(child, 0)
    child = None
    expected = {'success': 0, 'interrupt': 130}
    assert os.waitstatus_to_exitcode(status) == expected.get(scenario, 2)
    assert echo() == initial_echo
    assert password.strip() not in transcript
    assert (b'Persistence atteinte' in transcript) == (scenario == 'success')
    if scenario in {'masking-unavailable', 'masking-ineffective'} | reject_before_prompt:
        assert b'Mot de passe : ' not in transcript
    if scenario in reject_before_prompt:
        assert b'Adresse e-mail' not in transcript
        assert b'terminal interactif compatible' in transcript
finally:
    if child is not None:
        os.kill(child, signal.SIGKILL)
        os.waitpid(child, 0)
    os.close(fd)
    if fake_bin is not None:
        fake_bin.cleanup()
