const path = require('path');
const fs = require('fs');

/**
 * Get compatible PM2 app config object with automatic support for .nvmrc, 
 * and port allocation.
 */
module.exports = {
    apps: (function() {
        let nodeapp = require('/usr/local/hestia/plugins/nodeapp/nodeapp.js')(__filename);

        // Launch vitepress directly from the global nvm install. Linking it into
        // node_modules (npm link) leaves a symlink that `npm install` prunes as
        // an extraneous package, breaking the next start or restart.
        const prefix = path.resolve(path.dirname(nodeapp.interpreter), '..');
        const vitepress = path.join(prefix, 'lib', 'node_modules', 'vitepress');
        nodeapp.script = path.join(vitepress, 'bin', 'vitepress.js');

        // docs/.vitepress/config.mjs imports 'vitepress' as an ES module, which
        // Node resolves from docs/node_modules upward. Keep a symlink there
        // (outside nodeapp/node_modules, which npm install manages/prunes).
        try {
            const docsModules = path.join(nodeapp.cwd, 'docs', 'node_modules');
            fs.mkdirSync(docsModules, { recursive: true });
            const link = path.join(docsModules, 'vitepress');
            let current = '';
            try { current = fs.readlinkSync(link); } catch (e) {}
            if (current !== vitepress) {
                if (current !== '') fs.unlinkSync(link);
                fs.symlinkSync(vitepress, link, 'dir');
            }
        } catch (e) {
            console.error('vitepress: could not link docs/node_modules/vitepress:', e.message);
        }

        let args = ' docs --port ' + nodeapp._port + ' --host 127.0.0.1';
        if ( fs.existsSync(nodeapp.cwd + '/.debug') ) {
            args = 'dev' + args;
        }else{
            args = 'preview' + args;
        }
        nodeapp.args = args;
        return [nodeapp];
    })()
}
