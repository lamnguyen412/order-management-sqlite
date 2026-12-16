(() => {
  const forms = [...document.forms];
  const initial = new Map(
    forms.map((form) => [form, new URLSearchParams(new FormData(form)).toString()]),
  );
  const dirty = () =>
    forms.some((form) => new URLSearchParams(new FormData(form)).toString() !== initial.get(form));
  const hint = document.getElementById('dirtyHint');
  document.addEventListener('input', () => {
    if (hint) hint.hidden = !dirty();
  });
  let lastInteraction = 0;
  for (const type of ['pointerdown', 'keydown', 'wheel']) {
    document.addEventListener(
      type,
      () => {
        lastInteraction = Date.now();
      },
      { passive: true },
    );
  }
  const busy = () =>
    dirty() ||
    Date.now() - lastInteraction < 8000 ||
    ['INPUT', 'SELECT', 'TEXTAREA'].includes(document.activeElement?.tagName);
  let polling = false;
  setInterval(async () => {
    if (polling || document.hidden || busy()) return;
    polling = true;
    try {
      const response = await fetch('quan-ly-don-hang.php?api=revision', { cache: 'no-store' });
      if (!response.ok) throw new Error('Connection failed');
      const data = await response.json();
      if (busy()) return;
      if (data.revision !== document.body.dataset.revision) {
        location.reload();
        return;
      }
    } catch {
      /* Keep the visible tracking details while retrying. */
    } finally {
      polling = false;
    }
  }, 15000);
})();
