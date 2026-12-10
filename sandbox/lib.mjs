// Shared by the e2e scripts: run a command in one of the sandbox's containers.
//
// composeExec(['-u', 'www-data', 'dolibarr', 'php', ...]) does what
// `docker compose exec -T -u www-data dolibarr php ...` does, but through `docker exec`
// on the container's id, looked up once per script. The e2e scripts make a few hundred
// of these calls, and `docker compose` reads the project again on every one of them.
import { execFileSync } from 'node:child_process';

const ids = {};
function container(service) {
  if (!ids[service]) {
    ids[service] = execFileSync('docker', ['compose', 'ps', '-q', service], { encoding: 'utf8' }).trim();
    if (!ids[service]) throw new Error(`the sandbox's ${service} container is not running`);
  }
  return ids[service];
}

// args: optional '-u', user pairs, then the service name, then the command and its arguments.
// opts: as for execFileSync; with opts.input the input goes to the command's stdin.
export function composeExec(args, opts = {}) {
  const flags = [];
  let i = 0;
  while (args[i] === '-u') {
    flags.push('-u', args[i + 1]);
    i += 2;
  }
  if (opts.input !== undefined) flags.push('-i');
  return execFileSync('docker', ['exec', ...flags, container(args[i]), ...args.slice(i + 1)], opts);
}
