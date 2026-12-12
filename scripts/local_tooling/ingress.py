"""Operate shared HTTPS for this framework's own registered worktree."""
import argparse
from pathlib import Path
import subprocess
import sys

from .ingress_client import current_binding, executable, preview, supplier as discover
from .resources import Hold, require
from .runtime import selected


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=('preview', 'certificate', 'herd-config'))
    parser.add_argument('--supplier', type=Path, help='Absolute Fight Agent OS checkout')
    parser.add_argument('--worktree', help='Exact isolated checkout path. Defaults to this linked checkout.')
    parser.add_argument('--certificate-action', choices=('setup', 'renew', 'restore', 'status', 'remove'))
    args = parser.parse_args()

    supplier = args.supplier or discover()
    require(supplier is not None, 'Select --supplier or install a local ingress supplier first')
    ingress = executable(supplier, 'ingress')
    root = Path.cwd().resolve()
    selector = args.worktree
    safe, checkout, project, _, isolated = selected(root, selector, main=args.action == 'herd-config')
    command = [ingress, args.action, '--consumer-root', str(safe)]
    if args.action == 'herd-config':
        require(not args.worktree, 'Herd config includes all registered previews for this framework')
    else:
        if selector is not None:
            require(isolated and str(checkout) == selector, 'Select an exact isolated worktree path')
        if isolated:
            command += ['--worktree', str(checkout)]
    if args.certificate_action:
        require(args.action == 'certificate', 'Certificate action belongs to the certificate command')
        command += ['--certificate-action', args.certificate_action]
    if args.action == 'preview':
        binding = current_binding(supplier, safe, checkout)
        preview(supplier, safe, checkout, project, binding)
        return 0
    return subprocess.run(command, cwd=supplier).returncode


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (Hold, OSError, ValueError, KeyError, subprocess.SubprocessError) as error:
        print('Framework ingress incomplete: ' + str(error), file=sys.stderr)
        sys.exit(1)
