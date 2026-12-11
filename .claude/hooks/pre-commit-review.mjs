#!/usr/bin/env node
// Pre-Commit Code Review Hook (Suggestion Only)
// Suggests code-review skill before git commit

import { readFileSync } from 'node:fs';

function readStdinJson() {
  if (process.stdin.isTTY) return null;
  try {
    const raw = readFileSync(0, 'utf8').trim();
    return raw ? JSON.parse(raw) : null;
  } catch {
    return null;
  }
}

let bashCommand = process.env.TOOL_INPUT_command;
if (bashCommand === undefined) {
  const input = readStdinJson();
  bashCommand = input?.tool_input?.command ?? '';
}

// Only trigger on git commit commands
if (!bashCommand.includes('git commit')) {
  process.exit(0);
}

// Skip if it's amend or other special commits
if (bashCommand.includes('--amend')) {
  process.exit(0);
}

console.log('');
console.log('\u{1F4A1} Tip: Consider using /code-review skill before committing for:');
console.log('   - Security audit (OWASP Top 10)');
console.log('   - API design review');
console.log('   - Code quality check');
console.log('');
