"""Use the installed Fight binding and qualify the checkout's private TLS relay."""
import ipaddress
import json
import os
from pathlib import Path
import re
import subprocess
import sys

from .resources import query, require, text, write_private


def config_path():
    base = Path(os.environ.get('XDG_CONFIG_HOME', str(Path.home() / '.config')))
    if not base.is_absolute():
        raise ValueError('XDG_CONFIG_HOME must be absolute')
    path = base / 'fight/local-ingress.json'
    if path != path.resolve():
        raise ValueError('Aliased local ingress discovery refused')
    return path


def executable(root, name):
    path = root / 'bin' / name
    require(root.is_absolute() and path == path.resolve() and path.is_file() and os.access(path, os.X_OK),
            'Fight ingress supplier unavailable: select an exact checkout with executable bin/' + name)
    return path


def supplier():
    value = os.environ.get('FIGHT_INGRESS_SUPPLIER')
    if value is None:
        path = config_path()
        if not path.exists():
            return None
        discovery = json.loads(path.read_text())
        value = discovery.get('supplier') if isinstance(discovery, dict) else None
    require(isinstance(value, str) and value, 'Invalid Fight ingress discovery pointer; set a supplier checkout path')
    return Path(value)


def ensure(provider, root, checkout, task=None):
    executable(provider, 'ingress')
    args = [executable(provider, 'local-domain'), 'ensure', '--project-root', root]
    if checkout != root:
        args += ['--worktree', checkout]
    if task:
        args += ['--task', task]
    result = subprocess.run(args, capture_output=True, text=True)
    require(result.returncode == 0, result.stderr.strip() or 'Fight local host registration failed')
    binding = json.loads(result.stdout)
    if binding is None:
        return None
    label = r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?'
    require(isinstance(binding, dict)
            and isinstance(binding.get('id'), str)
            and re.fullmatch(r'[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}', binding['id'])
            and isinstance(binding.get('host'), str) and len(binding['host']) <= 253
            and re.fullmatch(label + r'(?:\.' + label + r')+', binding['host']),
            'Invalid enrolled binding from Fight local-domain ensure')
    return binding


def origin_file(checkout):
    path = checkout / 'var/runtime/enrolled-preview.json'
    require(path.resolve() == path, 'Aliased enrolled preview settings refused')
    return path


def clear_origin(checkout):
    path = origin_file(checkout)
    if path.exists():
        write_private(path, 'null\n')


def owned_container(checkout, project, service):
    labels = {'io.fight.checkout': str(checkout), 'com.docker.compose.project': project,
              'com.docker.compose.service': service}
    command = ['docker', 'ps', '-q']
    for key, value in labels.items():
        command += ['--filter', 'label=' + key + '=' + value]
    ids = text(command, checkout).splitlines()
    require(len(ids) == 1, 'Expected one running checkout-owned ' + service)
    item, = query(['docker', 'inspect', '--type', 'container', ids[0]], checkout)
    require(item['State']['Running'] and all(item['Config']['Labels'].get(key) == value
            for key, value in labels.items()), 'Checkout container changed: ' + service)
    return item


def qualify_origin(root, checkout, project, binding):
    # Fight's preview owns a TLS-only gateway and a Unix-socket relay with no published ports.
    gateway = owned_container(checkout, project, 'fight-https-preview')
    relay = owned_container(checkout, project, 'fight-preview-relay')
    app = owned_container(checkout, project, 'app')
    web = owned_container(checkout, project, 'web')
    state = root / 'var/worktrees' / project / 'ingress-preview'
    private = project + '_default'
    endpoint = relay['NetworkSettings']['Networks'].get(private, {})
    network, = query(['docker', 'network', 'inspect', private], checkout)
    labels = network['Labels'] or {}
    require(network['Driver'] == 'bridge' and network['Scope'] == 'local'
            and labels.get('com.docker.compose.project') == project
            and labels.get('io.fight.checkout') == str(checkout)
            and network['Id'] == endpoint.get('NetworkID')
            and set(relay['NetworkSettings']['Networks']) == {private}
            and set(gateway['NetworkSettings']['Networks']) == {'fight-local-ingress'}
            and all(item['NetworkSettings']['Networks'].get(private, {}).get('NetworkID') == network['Id']
                    for item in (app, web)), 'Preview is not connected through the selected checkout bridge')
    for item, writable in ((gateway, False), (relay, True)):
        mounts = {mount['Destination']: (mount['Source'], mount['RW']) for mount in item['Mounts']
                  if mount['Type'] == 'bind'}
        require(not item['HostConfig']['PortBindings']
                and mounts.get('/etc/fight-preview') == (str(state / 'config'), False)
                and mounts.get('/run/fight-preview') == (str(state / 'socket'), writable),
                'Preview gateway and relay do not share the owned private socket')
    require({'FIGHT_LOCAL_INGRESS=1', 'FIGHT_LOCAL_CHECKOUT=' + binding['id'],
             'VIRTUAL_HOST=' + binding['host'], 'VIRTUAL_PROTO=https', 'VIRTUAL_PORT=8443'}
            <= set(gateway['Config']['Env']), 'Running preview does not match the enrolled binding')
    peer = endpoint.get('IPAddress', '')
    alias = relay['Id'][:12]
    require(re.fullmatch(r'[a-f0-9]{64}', relay['Id']) and peer
            and not ipaddress.IPv4Address(peer).is_loopback
            and alias in endpoint.get('DNSNames', []), 'Missing native IPv4 relay endpoint identity')
    addresses = query(['docker', 'exec', app['Id'], 'php', '-r',
                       'echo json_encode(gethostbynamel($argv[1]));', alias], checkout)
    require(addresses == [peer], 'The checkout app cannot resolve one owned relay address')
    write_private(origin_file(checkout), json.dumps({'host': binding['host'], 'peer': peer, 'alias': alias}) + '\n')


def preview(provider, root, checkout, project, binding):
    args = [executable(provider, 'ingress'), 'preview', '--consumer-root', root]
    if checkout != root:
        args += ['--worktree', checkout]
    if binding is not None:
        args += ['--expect-binding', binding['id'] + ':' + binding['host']]
    result = subprocess.run(args, capture_output=True, text=True)
    require(result.returncode == 0, result.stderr.strip() or 'Fight ingress preview failed')
    if result.stderr:
        print(result.stderr.rstrip(), file=sys.stderr, flush=True)
    if binding is not None:
        ready = 'Project preview ready: https://' + binding['host']
        require(ready in result.stdout.splitlines(), 'Fight ingress did not confirm the exact enrolled HTTPS URL')
        qualify_origin(root, checkout, project, binding)
        print(ready, flush=True)
    else:
        clear_origin(checkout)
        print(result.stdout.strip(), flush=True)
