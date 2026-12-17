import { spawnSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';
import { copyFileSync, existsSync, mkdirSync, openSync, closeSync, readFileSync, renameSync, unlinkSync, writeFileSync } from 'node:fs';
import { get } from 'node:https';
import { basename, dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../', import.meta.url));
const store = join(root, 'output', 'preprod');
const statePath = join(store, 'state.json');
const accessPath = join(store, 'access.txt');
const certificatePath = join(store, 'localhost.crt');
const project = 'causette-preprod-' + createHash('sha256').update(root).digest('hex').slice(0, 10);
const composeArgs = ['compose', '--project-name', project, '--file', join(root, 'scripts', 'preprod', 'compose.yml')];
const url = 'https://causette.localhost:39443';
const random = () => randomBytes(32).toString('hex');

function docker(args, { env = process.env, capture = false } = {}) {
    const result = spawnSync('docker', args, {
        cwd: root, env, encoding: 'utf8', stdio: capture ? ['ignore', 'pipe', 'inherit'] : 'inherit', windowsHide: true,
    });
    if (result.error) throw result.error;
    if (result.status !== 0) throw new Error(`Docker ${args[0]} failed (exit ${result.status ?? result.signal}).`);
    return result.stdout?.trim();
}

function requireLocalDocker() {
    const endpoint = (!process.env.DOCKER_CONTEXT && process.env.DOCKER_HOST) || docker(
        ['context', 'inspect', '--format', '{{.Endpoints.docker.Host}}'], { capture: true }
    );
    if (!/^npipe:\/\/\/\/\.\/pipe\/[\w.-]+$/.test(endpoint) && !/^unix:\/\/\/[^/]/.test(endpoint)) {
        throw new Error('Select a local Docker Desktop or Unix socket context.');
    }
    delete process.env.DOCKER_CONTEXT;
    process.env.DOCKER_HOST = endpoint;
}

function archiveDigest(path) {
    return createHash('sha256').update(readFileSync(path)).digest('hex');
}

function stageArchive(candidate) {
    const source = resolve(candidate);
    if (!source.toLowerCase().endsWith('.zip')) throw new Error('Provide a Causette validation ZIP.');
    const expected = readFileSync(source + '.sha256', 'utf8').match(/^([a-f0-9]{64})\s/i)?.[1]?.toLowerCase();
    if (!expected || archiveDigest(source) !== expected) throw new Error('The archive does not match its SHA-256 file.');
    const target = join(store, expected + '.zip');
    if (!existsSync(target) || archiveDigest(target) !== expected) {
        copyFileSync(source, target + '.tmp');
        renameSync(target + '.tmp', target);
    }
    verifyArchive(target, expected);
    return { digest: expected, filename: basename(source) };
}

function verifyArchive(archive, digest) {
    if (archiveDigest(archive) !== digest) throw new Error('The local archive has changed. Select a verified ZIP.');
    const installedPhp = process.platform === 'win32' && existsSync('C:/PHP/php.exe') ? 'C:/PHP/php.exe' : 'php';
    const php = process.env.CAUSETTE_PHP || installedPhp;
    const options = process.platform === 'win32' && existsSync(join(dirname(php), 'ext', 'php_zip.dll'))
        ? ['-n', '-d', `extension_dir=${join(dirname(php), 'ext')}`, '-d', 'extension=zip']
        : [];
    const result = spawnSync(php, [
        ...options, join(root, 'scripts', 'package-validation.php'), '--verify', archive, '--sha256', digest,
    ], { cwd: root, stdio: 'inherit', windowsHide: true });
    if (result.error) throw result.error;
    if (result.status !== 0) throw new Error('Package verification failed. Use a PHP CLI with the zip extension.');
}

function compose(state, args) {
    return docker([...composeArgs, ...args], { env: {
        ...process.env,
        CAUSETTE_PREPROD_ARCHIVE: join(store, state.digest + '.zip').replaceAll('\\', '/'),
        CAUSETTE_PREPROD_ARCHIVE_SHA256: state.digest,
        CAUSETTE_PREPROD_DB_PASSWORD: state.dbPassword,
        CAUSETTE_PREPROD_DB_ROOT_PASSWORD: state.dbRootPassword,
        CAUSETTE_PREPROD_BOOTSTRAP_TOKEN: state.bootstrapToken,
    } });
}

function showDetails(state) {
    console.log(`\nLocal preproduction: ${url}\nSelected ZIP: ${state.filename}\nSHA-256: ${state.digest}\nLocal access: ${accessPath}`);
}

function checkLocalListener() {
    const origin = new URL(url);
    return new Promise((resolve, reject) => {
        const request = get({
            hostname: '127.0.0.1', port: origin.port, servername: origin.hostname, path: '/robots.txt',
            headers: { Host: origin.host }, ca: readFileSync(certificatePath), timeout: 5000,
        }, response => {
            response.resume();
            if (response.statusCode === 200) resolve();
            else reject(new Error(`The local HTTPS listener returned HTTP ${response.statusCode}.`));
        });
        request.on('timeout', () => request.destroy(new Error('The local HTTPS listener did not respond.')));
        request.on('error', reject);
    });
}

async function start(state, candidate) {
    if (!candidate && !state) throw new Error('Provide a ZIP the first time: node scripts/preprod.mjs start <ZIP>');
    const selection = candidate ? stageArchive(candidate) : state;
    if (!candidate) verifyArchive(join(store, state.digest + '.zip'), state.digest);
    const credentials = state ?? {
        dbPassword: random(), dbRootPassword: random(), bootstrapToken: random(), adminPassword: random(),
    };
    state = { ...credentials, ...selection };
    const temporary = statePath + '.tmp';
    writeFileSync(temporary, JSON.stringify(state, null, 2) + '\n', { mode: 0o600 });
    renameSync(temporary, statePath);
    writeFileSync(accessPath, [
        url, 'First installation: ' + url + '/install', 'Installer token: ' + state.bootstrapToken,
        'Suggested local administrator username: preprod', 'Suggested email: preprod@example.test',
        'Suggested local administrator password: ' + state.adminPassword, '',
    ].join('\n'), { mode: 0o600 });
    compose(state, ['up', '--detach', '--wait', '--wait-timeout', '80', '--pull', 'never']);
    compose(state, ['cp', 'web:/preprod-tls/localhost.crt', certificatePath]);
    await checkLocalListener();
    showDetails(state);
}

async function main() {
    const [action, candidate, extra] = process.argv.slice(2);
    if (!['start', 'stop', 'status', 'logs'].includes(action) || extra || (candidate && action !== 'start')) {
        throw new Error('Usage: node scripts/preprod.mjs start [ZIP] | stop | status | logs');
    }
    requireLocalDocker();
    mkdirSync(store, { recursive: true, mode: 0o700 });
    const lockPath = join(store, 'operation.lock');
    const lock = openSync(lockPath, 'wx', 0o600);
    try {
        const state = existsSync(statePath) ? JSON.parse(readFileSync(statePath, 'utf8')) : null;
        if (action === 'start') {
            await start(state, candidate);
        } else if (!state) {
            console.log('Local preproduction has not been started.');
        } else if (action === 'stop') {
            compose(state, ['stop']);
        } else if (action === 'logs') {
            compose(state, ['logs', '--tail', '80']);
        } else {
            compose(state, ['ps', '--all']);
            showDetails(state);
        }
    } finally {
        closeSync(lock);
        unlinkSync(lockPath);
    }
}

main().catch(error => {
    console.error(error.message);
    process.exitCode = 1;
});
