'use strict';

const fs = require('fs');
const os = require('os');
const path = require('path');
const vscode = require('vscode');
const { LanguageClient } = require('vscode-languageclient/node');

/** @type {LanguageClient | undefined} */
let client;

/** @type {vscode.OutputChannel | undefined} */
let outputChannel;

/**
 * Resolves how to invoke `tphp lsp` for the active workspace.
 *
 * @param {string | undefined} workspaceRoot
 * @returns {{ command: string, args: string[], cwd: string | undefined }}
 */
function resolveServerCommand(workspaceRoot) {
  const cfg = vscode.workspace.getConfiguration('typephp.lsp');
  const phpPath = (cfg.get('phpPath', 'php') || 'php').trim();
  const explicitTphp = (cfg.get('tphpPath', '') || '').trim();
  const explicitBackend = (cfg.get('backendPath', '') || '').trim();

  const extraArgs = [];
  if (explicitBackend !== '') {
    extraArgs.push(`--backend=${explicitBackend}`);
  }

  /** @type {string[]} */
  const candidates = [];
  if (explicitTphp !== '') {
    candidates.push(explicitTphp);
  }
  if (workspaceRoot) {
    candidates.push(path.join(workspaceRoot, 'bin', 'tphp'));
    candidates.push(path.join(workspaceRoot, 'vendor', 'bin', 'tphp'));
  }
  candidates.push(path.join(os.homedir(), '.local', 'bin', 'tphp'));

  for (const candidate of candidates) {
    if (candidate && fs.existsSync(candidate)) {
      const isBat = candidate.toLowerCase().endsWith('.bat') || candidate.toLowerCase().endsWith('.cmd');
      if (isBat) {
        return {
          command: candidate,
          args: ['lsp', ...extraArgs],
          cwd: workspaceRoot,
        };
      }

      return {
        command: phpPath,
        args: [candidate, 'lsp', ...extraArgs],
        cwd: workspaceRoot,
      };
    }
  }

  return {
    command: 'tphp',
    args: ['lsp', ...extraArgs],
    cwd: workspaceRoot,
  };
}

/**
 * Starts (or restarts) the TypePHP Language Server client.
 */
async function startClient() {
  const cfg = vscode.workspace.getConfiguration('typephp.lsp');
  if (!cfg.get('enabled', true)) {
    return;
  }

  const workspaceFolder = vscode.workspace.workspaceFolders && vscode.workspace.workspaceFolders[0];
  const workspaceRoot = workspaceFolder ? workspaceFolder.uri.fsPath : undefined;
  const resolved = resolveServerCommand(workspaceRoot);

  if (!outputChannel) {
    outputChannel = vscode.window.createOutputChannel('TypePHP Language Server');
  }

  outputChannel.appendLine(
    `[typephp] Starting LSP: ${resolved.command} ${resolved.args.join(' ')}` +
      (resolved.cwd ? ` (cwd: ${resolved.cwd})` : '')
  );

  const serverOptions = {
    command: resolved.command,
    args: resolved.args,
    options: resolved.cwd ? { cwd: resolved.cwd } : undefined,
  };

  const clientOptions = {
    documentSelector: [
      { scheme: 'file', language: 'tphp' },
      { scheme: 'untitled', language: 'tphp' },
    ],
    outputChannel,
    traceOutputChannel: outputChannel,
  };

  client = new LanguageClient(
    'typephp',
    'TypePHP Language Server',
    serverOptions,
    clientOptions
  );

  try {
    await client.start();
  } catch (err) {
    outputChannel.appendLine(`[typephp] Failed to start language server: ${err && err.message ? err.message : String(err)}`);
    vscode.window.showErrorMessage(
      `TypePHP Language Server failed to start. Check "TypePHP Language Server" in Output for details.`
    );
  }
}

async function stopClient() {
  if (!client) {
    return;
  }

  const active = client;
  client = undefined;
  await active.stop();
}

/**
 * @param {vscode.ExtensionContext} context
 */
async function activate(context) {
  context.subscriptions.push(
    vscode.commands.registerCommand('typephp.restartServer', async () => {
      if (outputChannel) {
        outputChannel.appendLine('[typephp] Restarting language server...');
      }
      await stopClient();
      await startClient();
    })
  );

  context.subscriptions.push(
    vscode.workspace.onDidChangeConfiguration(async (event) => {
      if (event.affectsConfiguration('typephp.lsp')) {
        await stopClient();
        await startClient();
      }
    })
  );

  await startClient();
}

async function deactivate() {
  await stopClient();
  if (outputChannel) {
    outputChannel.dispose();
    outputChannel = undefined;
  }
}

module.exports = {
  activate,
  deactivate,
};
