#!/usr/bin/env node
// Post-Implementation Hook (Suggestion Only)
// Suggests relevant skills after code changes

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

let toolName = process.env.TOOL_NAME;
let filePath = process.env.TOOL_INPUT_file_path;

if (toolName === undefined && filePath === undefined) {
  const input = readStdinJson();
  toolName = input?.tool_name ?? '';
  filePath = input?.tool_input?.file_path ?? '';
}

toolName = toolName ?? '';
filePath = filePath ?? '';

// Only trigger on Edit/Write completion
if (toolName !== 'Edit' && toolName !== 'Write') {
  process.exit(0);
}

// Skip if no file path
if (!filePath) {
  process.exit(0);
}

// Normalize Windows backslashes to forward slashes for cross-platform matching
const normalizedPath = filePath.replace(/\\/g, '/');
const paddedPath = normalizedPath.startsWith('/') ? normalizedPath : `/${normalizedPath}`;

// Skip non-code files
if (/\.(?:md|json|ya?ml|sh)$/.test(normalizedPath)) {
  process.exit(0);
}

// Skip test files
if (
  normalizedPath.includes('test') ||
  normalizedPath.includes('spec') ||
  normalizedPath.endsWith('Test.php')
) {
  process.exit(0);
}

// Skip agent/hook/skill files
if (paddedPath.includes('/.claude/')) {
  process.exit(0);
}

// Suggest relevant skills based on file type
if (paddedPath.includes('/frontend/')) {
  console.log('');
  console.log('\u{1F4A1} Frontend change detected. Available skills:');
  console.log('   /testing - UI/responsive testing');
  console.log('   /code-review - Security + quality review');
  console.log('');
} else if (paddedPath.includes('/backend/')) {
  if (paddedPath.includes('/migrations/')) {
    console.log('');
    console.log('\u{1F4A1} Migration detected. Available skills:');
    console.log('   /database-ops - Validate migration safety');
    console.log('');
  } else if (paddedPath.includes('/routes/')) {
    console.log('');
    console.log('\u{1F4A1} API route change detected. Available skills:');
    console.log('   /code-review - API design + security review');
    console.log('   /testing - Backend API tests');
    console.log('');
  } else {
    console.log('');
    console.log('\u{1F4A1} Backend change detected. Available skills:');
    console.log('   /testing - PHPUnit tests');
    console.log('   /code-review - Security + quality review');
    console.log('');
  }
}
