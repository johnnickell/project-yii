"""Use the installed Fight binding and qualify the checkout's private TLS relay."""
import ipaddress
import json
import os
from pathlib import Path
import re
import subprocess
import sys

from .resources import Hold, query, require, text, write_private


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


def local_domain(provider, action, *options):
    result = subprocess.run([executable(provider, 'local-domain'), action, *options],
                            capture_output=True, text=True)
    require(result.returncode == 0, result.stderr.strip() or 'Fight local-domain ' + action + ' failed')
    return json.loads(result.stdout)


def valid_binding(binding):
    label = r'[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?'
    require(isinstance(binding, dict)
            and isinstance(binding.get('id'), str)
            and re.fullmatch(r'[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}', binding['id'])
            and isinstance(binding.get('host'), str) and len(binding['host']) <= 253
            and re.fullmatch(label + r'(?:\.' + label + r')+', binding['host']),
            'Invalid enrolled binding from Fight local-domain')
    return binding


def ensure(provider, root, checkout, task=None):
    executable(provider, 'ingress')
    options = ['--project-root', root]
    if checkout != root:
        options += ['--worktree', checkout]
    if task:
        options += ['--task', task]
    binding = local_domain(provider, 'ensure', *options)
    return None if binding is None else valid_binding(binding)


def git_admin(checkout):
    return Path(text(['git', 'rev-parse', '--absolute-git-dir'], checkout)).resolve()


def current_binding(provider, root, checkout):
    # Status is read-only. Preview validates any selected row against native checkout identity.
    inventory = local_domain(provider, 'status')
    require(isinstance(inventory, dict) and inventory.get('version') in (1, 2)
            and isinstance(inventory.get('projects'), dict), 'Invalid Fight local-domain status inventory')
    projects = inventory['projects']
    if str(root) not in projects:
        return None
    project = projects[str(root)]
    require(isinstance(project, dict) and isinstance(project.get('bindings'), dict),
            'Invalid project bindings in Fight local-domain status')
    key = git_admin(checkout).relative_to(git_admin(root)).as_posix()
    bindings = project['bindings']
    return valid_binding(bindings[key]) if key in bindings else None


def origin_file(checkout):
    path = checkout / 'var/runtime/enrolled-preview.json'
    require(path.resolve() == path, 'Aliased enrolled preview settings refused')
    return path


def saved_origin(checkout):
    try:
        return origin_file(checkout).read_text().strip() != 'null'
    except FileNotFoundError:
        return False


def require_unbound(checkout, *, supplier_discovered=True):
    if saved_origin(checkout):
        evidence = 'saved HTTPS origin'
    else:
        marker = git_admin(checkout) / 'fight-local-checkout-id'
        if not (marker.exists() or marker.is_symlink()):
            return
        evidence = 'a Fight checkout marker'
    if not supplier_discovered:
        raise Hold('Fight ingress supplier not discovered for this enrolled checkout; '
                   'set FIGHT_INGRESS_SUPPLIER or restore local-domain discovery')
    # Fight status has no retirement record that can disambiguate a retained marker.
    raise Hold(f'Fight returned no binding for a checkout with {evidence}; '
               'verify the selected supplier with bin/local-domain status and reconcile enrollment before retrying')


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
    else:
        require_unbound(checkout)
    result = subprocess.run(args, capture_output=True, text=True)
    require(result.returncode == 0, result.stderr.strip() or 'Fight ingress preview failed')
    if result.stderr:
        print(result.stderr.rstrip(), file=sys.stderr, flush=True)
    ready = 'Project preview ready: https://' + (binding['host'] if binding is not None else project + '.localhost')
    require(ready in result.stdout.splitlines(), 'Fight ingress did not confirm the selected HTTPS URL; '
            'check for an enrollment change before retrying')
    if binding is not None:
        qualify_origin(root, checkout, project, binding)
    print(ready, flush=True)
