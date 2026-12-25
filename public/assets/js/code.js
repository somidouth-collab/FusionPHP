(() => {
  'use strict';

  // Single locked theme derived from fusionphpstyle.css code tokens
  const STYLE_ID = 'fusionphp-code-theme';
  const CSS = `
    .code-block {
      --code-bg: #141d2e;
      --code-toolbar-bg: #1e2b42;
      --code-border-color: #3d4e69;
      --code-fg: #e4ecfb;
      --code-label-fg: #c1d2f1;
      --code-kw: #d9b5ff;
      --code-str: #8ee3c5;
      --code-cmt: #a7b8d4;
      --code-num: #ffd166;

      margin-block: 1rem;
      min-inline-size: 0;
      border: 1px solid var(--code-border-color);
      border-radius: 0.75rem;
      background: var(--code-bg);
      color: var(--code-fg);
      overflow: hidden;
      box-shadow: 0 4px 6px rgba(0, 0, 0, 0.12);
    }

    .code-block .code-toolbar {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 0.75rem;
      padding: 0.5rem clamp(0.875rem, 3vw, 1.25rem);
      border-block-end: 1px solid var(--code-border-color);
      background: var(--code-toolbar-bg);
      color: var(--code-label-fg);
      font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
      font-size: 0.75rem;
      font-weight: 600;
      line-height: 1.4;
      letter-spacing: 0.03em;
    }

    .code-block .code-copy {
      appearance: none;
      border: 1px solid var(--code-border-color);
      background: rgba(255, 255, 255, 0.04);
      color: var(--code-fg);
      border-radius: 0.375rem;
      padding: 0.2rem 0.6rem;
      font: inherit;
      font-size: 0.7rem;
      cursor: pointer;
      transition: background-color 150ms ease, border-color 150ms ease;
    }

    .code-block .code-copy:hover {
      background: rgba(255, 255, 255, 0.12);
      border-color: var(--code-label-fg);
    }

    .code-block .code-copy[data-copied="true"] {
      border-color: var(--code-str);
      color: var(--code-str);
    }

    .code-block pre {
      margin: 0;
      padding: clamp(0.875rem, 3vw, 1.25rem);
      max-inline-size: 100%;
      overflow-x: auto;
      border: 0;
      border-radius: 0;
      background: transparent;
      color: var(--code-fg);
      font-family: ui-monospace, SFMono-Regular, Consolas, "Liberation Mono", monospace;
      font-size: 0.875rem;
      line-height: 1.65;
      tab-size: 4;
    }

    .code-block pre code {
      display: block;
      padding: 0;
      background: transparent;
      color: inherit;
      font-size: inherit;
      overflow-wrap: normal;
    }

    /* Inline <code> outside <pre> */
    :not(pre) > code {
      padding: 0.15em 0.42em;
      border: 1px solid #3d4e69;
      border-radius: 0.25rem;
      background-color: #1e2b42;
      color: #e4ecfb;
      font-family: ui-monospace, SFMono-Regular, Consolas, "Liberation Mono", monospace;
      font-size: 0.875em;
      overflow-wrap: anywhere;
    }

    .code-keyword { color: var(--code-kw); font-weight: 500; }
    .code-string  { color: var(--code-str); }
    .code-comment { color: var(--code-cmt); font-style: italic; }
    .code-number  { color: var(--code-num); }
  `;

  const KEYWORDS = new Set([
    'abstract', 'as', 'async', 'await', 'break', 'case', 'catch', 'class',
    'const', 'continue', 'declare', 'default', 'delete', 'do', 'echo', 'else',
    'elseif', 'enum', 'export', 'extends', 'false', 'final', 'finally', 'fn',
    'for', 'foreach', 'from', 'function', 'if', 'implements', 'import', 'in',
    'instanceof', 'interface', 'let', 'match', 'namespace', 'new', 'null',
    'private', 'protected', 'public', 'readonly', 'return', 'static', 'switch',
    'this', 'throw', 'trait', 'true', 'try', 'typeof', 'use', 'var', 'void',
    'while', 'yield'
  ]);

  const TOKEN_REGEX =
    /(\/\*[\s\S]*?\*\/|\/\/[^\n]*|#[^\n]*)|(`(?:\\[\s\S]|[^\\`])*`|"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*')|\b(\d+(?:\.\d+)?)\b|\b([A-Za-z_$][\w$]*)\b/g;

  function escapeHTML(str) {
    return str
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');
  }

  function highlight(raw) {
    let out = '';
    let lastIndex = 0;

    raw.replace(TOKEN_REGEX, (match, comment, string, number, word, offset) => {
      out += escapeHTML(raw.slice(lastIndex, offset));

      if (comment) {
        out += `<span class="code-comment">${escapeHTML(comment)}</span>`;
      } else if (string) {
        out += `<span class="code-string">${escapeHTML(string)}</span>`;
      } else if (number) {
        out += `<span class="code-number">${escapeHTML(number)}</span>`;
      } else if (word && KEYWORDS.has(word)) {
        out += `<span class="code-keyword">${escapeHTML(word)}</span>`;
      } else {
        out += escapeHTML(match);
      }

      lastIndex = offset + match.length;
      return match;
    });

    out += escapeHTML(raw.slice(lastIndex));
    return out;
  }

  function detectLabel(codeEl, preEl) {
    const explicit =
      codeEl.getAttribute('data-lang') ||
      preEl.getAttribute('data-lang') ||
      codeEl.getAttribute('data-label') ||
      preEl.getAttribute('data-label');

    if (explicit) return explicit.toUpperCase();

    const cls = `${codeEl.className} ${preEl.className}`;
    const match = cls.match(/\b(?:language|lang)-([a-z0-9_+-]+)\b/i);
    return match ? match[1].toUpperCase() : 'CODE';
  }

  function injectStyles() {
    if (document.getElementById(STYLE_ID)) return;
    const style = document.createElement('style');
    style.id = STYLE_ID;
    style.textContent = CSS;
    document.head.appendChild(style);
  }

  function enhanceCodeBlocks(root = document) {
    injectStyles();

    for (const codeEl of root.querySelectorAll('pre > code')) {
      const preEl = codeEl.parentElement;
      if (!preEl || preEl.dataset.codeEnhanced === 'true') continue;
      preEl.dataset.codeEnhanced = 'true';

      const rawText = codeEl.textContent ?? '';
      codeEl.innerHTML = highlight(rawText);

      // Wrap in .code-block if not already wrapped
      let wrapper = preEl.closest('.code-block');
      if (!wrapper) {
        wrapper = document.createElement('div');
        wrapper.className = 'code-block';
        preEl.parentNode.insertBefore(wrapper, preEl);
        wrapper.appendChild(preEl);
      }

      // Build toolbar with language label + copy button
      if (!wrapper.querySelector('.code-toolbar')) {
        const toolbar = document.createElement('div');
        toolbar.className = 'code-toolbar';

        const label = document.createElement('span');
        label.className = 'code-label-text';
        label.textContent = detectLabel(codeEl, preEl);

        const copyBtn = document.createElement('button');
        copyBtn.type = 'button';
        copyBtn.className = 'code-copy';
        copyBtn.textContent = 'Copy';
        copyBtn.setAttribute('aria-label', 'Copy code');

        toolbar.append(label, copyBtn);
        wrapper.insertBefore(toolbar, preEl);
      }
    }
  }

  // Delegated copy handler (mirrors fusionphp.js click delegation)
  document.addEventListener('click', async (event) => {
    const btn = event.target.closest?.('.code-copy');
    if (!btn) return;

    const codeEl = btn.closest('.code-block')?.querySelector('pre > code');
    if (!codeEl) return;

    try {
      await navigator.clipboard.writeText(codeEl.textContent ?? '');
      btn.textContent = 'Copied';
      btn.dataset.copied = 'true';
      setTimeout(() => {
        btn.textContent = 'Copy';
        delete btn.dataset.copied;
      }, 1600);
    } catch {
      btn.textContent = 'Failed';
    }
  });

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => enhanceCodeBlocks(), { once: true });
  } else {
    enhanceCodeBlocks();
  }

  // Optional helper if dynamic HTML is injected later
  window.CodeTheme = { render: enhanceCodeBlocks };
})();
