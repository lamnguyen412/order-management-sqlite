(() => {
  const data = window.kanbanData;
  const board = document.getElementById('board');
  const dialog = document.getElementById('moveDialog');
  const moveModal = bootstrap.Modal.getOrCreateInstance(dialog);
  const isMoveOpen = () => dialog.classList.contains('show');
  const form = document.getElementById('moveForm');
  const targetField = document.getElementById('targetStage');
  const search = document.getElementById('search');
  const warehouse = document.getElementById('warehouse');
  const message = document.getElementById('feedback');
  const esc = (value) =>
    String(value ?? '').replace(
      /[&<>"']/g,
      (char) =>
        ({
          '&': '&amp;',
          '<': '&lt;',
          '>': '&gt;',
          '"': '&quot;',
          "'": '&#39;',
        })[char],
    );
  const cash = (value) => Number(value).toLocaleString('vi-VN') + ' đ';
  function route(from, target) {
    if (from === target || !data.flows[from]) return null;
    const queue = [[from]],
      seen = new Set([from]);
    for (let i = 0; i < queue.length; i++) {
      for (const next of data.flows[queue[i].at(-1)] || []) {
        if (seen.has(next)) continue;
        const path = [...queue[i], next];
        if (next === target) return path;
        seen.add(next);
        queue.push(path);
      }
    }
    return null;
  }
  const isCorrection = (order, target) =>
    target !== order.undo_stage &&
    !route(order.stage, target) &&
    Boolean(route(target, order.stage));
  const canMoveTo = (order, target) =>
    order.undo_stage === target ||
    Boolean(route(order.stage, target)) ||
    isCorrection(order, target);
  const reachable = (order) =>
    Object.keys(data.stages).filter((target) => canMoveTo(order, target));
  let orders = data.orders;
  let selected = null;
  let dragged = null;
  let saving = false;
  let polling = false;
  let scrollFrame = null;
  let scrollDirection = 0;
  let scrollSpeed = 0;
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
  board.addEventListener(
    'scroll',
    () => {
      lastInteraction = Date.now();
    },
    { passive: true },
  );

  function scrollWhileDragging() {
    if (!dragged || !scrollDirection) {
      scrollFrame = null;
      return;
    }
    board.scrollLeft += scrollDirection * scrollSpeed;
    scrollFrame = requestAnimationFrame(scrollWhileDragging);
  }
  function stopAutoScroll() {
    scrollDirection = 0;
    if (scrollFrame !== null) cancelAnimationFrame(scrollFrame);
    scrollFrame = null;
  }
  function updateAutoScroll(event) {
    if (!dragged || board.scrollWidth <= board.clientWidth) return;
    const rect = board.getBoundingClientRect();
    const margin = 35;
    const edge = Math.min(100, rect.width / 4);
    let direction = 0;
    if (
      event.clientY >= rect.top - margin &&
      event.clientY <= rect.bottom + margin &&
      event.clientX >= rect.left - margin &&
      event.clientX <= rect.right + margin
    ) {
      if (event.clientX < rect.left + edge) direction = -1;
      else if (event.clientX > rect.right - edge) direction = 1;
    }
    if (direction < 0 && board.scrollLeft <= 0) direction = 0;
    if (direction > 0 && board.scrollLeft + board.clientWidth >= board.scrollWidth - 1)
      direction = 0;
    scrollDirection = direction;
    scrollSpeed = direction ? 26 : 0;
    if (!direction) stopAutoScroll();
    else if (scrollFrame === null) scrollFrame = requestAnimationFrame(scrollWhileDragging);
  }

  function report(text, error = false) {
    message.textContent = text;
    message.classList.toggle('error', error);
  }
  function matchingOrders() {
    const term = search.value.trim().toLocaleLowerCase('vi');
    return orders.filter((order) => {
      const blob = [order.tracking_code, order.full_name, order.phone]
        .join(' ')
        .toLocaleLowerCase('vi');
      return (
        (!term || blob.includes(term)) && (!warehouse.value || order.warehouse === warehouse.value)
      );
    });
  }
  function refreshWarehouses() {
    const previous = warehouse.value;
    const values = [...new Set(orders.map((o) => o.warehouse).filter(Boolean))].sort((a, b) =>
      a.localeCompare(b, 'vi'),
    );
    warehouse.innerHTML =
      '<option value="">Tất cả kho</option>' +
      values.map((v) => '<option value="' + esc(v) + '">' + esc(v) + '</option>').join('');
    warehouse.value = values.includes(previous) ? previous : '';
  }
  function render() {
    const previousScroll = board.scrollLeft;
    const filtered = matchingOrders();
    board.innerHTML = Object.keys(data.stages)
      .map((stage) => {
        const [label, color] = data.stages[stage];
        const items = filtered.filter((o) => o.stage === stage);
        const cards = items
          .map((o) => {
            const canMove = reachable(o).length > 0;
            return (
              '<article class="order-card card shadow-sm" draggable="' +
              canMove +
              '" data-id="' +
              o.order_id +
              '" data-stage="' +
              esc(o.stage) +
              '" tabindex="0" aria-label="' +
              esc(o.tracking_code + ' của ' + o.full_name + ', ' + label) +
              '">' +
              '<div class="card-title"><a href="tra-cuu-don-hang.php?q=' +
              encodeURIComponent(o.tracking_code) +
              '">' +
              esc(o.tracking_code) +
              '</a><span class="drag-handle" aria-hidden="true">' +
              (canMove ? '⠿' : '✓') +
              '</span></div>' +
              '<p class="card-customer">' +
              esc(o.full_name) +
              '</p><div class="card-phone">' +
              esc(o.phone || 'Chưa có số điện thoại') +
              '</div>' +
              '<div class="card-goods">' +
              esc(o.goods || 'Chưa có hàng hóa') +
              '</div><div class="card-location">⌖ ' +
              esc(o.current_location || 'Chưa ghi nhận vị trí') +
              '</div>' +
              '<div class="card-bottom"><strong>' +
              cash(o.cod) +
              '</strong>' +
              (canMove
                ? '<button type="button" class="move-card" data-id="' +
                  o.order_id +
                  '">Chuyển trạng thái</button>'
                : '<small>Đã kết thúc</small>') +
              '</div>' +
              '<span class="card-date">' +
              esc(o.order_date) +
              '</span></article>'
            );
          })
          .join('');
        return (
          '<section class="kanban-column card" data-stage="' +
          esc(stage) +
          '" style="--stage-color:' +
          color +
          '"><header class="column-header"><h2>' +
          esc(label) +
          '</h2><span>' +
          items.length +
          '</span></header><div class="column-body">' +
          (cards || '<div class="empty-column">Chưa có đơn</div>') +
          '</div></section>'
        );
      })
      .join('');
    board.scrollLeft = previousScroll;
  }
  function openMove(order, suggested) {
    const allowed = reachable(order);
    if (!allowed.length) return;
    selected = order;
    form.reset();
    document.getElementById('moveError').textContent = '';
    document.getElementById('moveCode').textContent = order.tracking_code + ' · ' + order.full_name;
    targetField.innerHTML = allowed
      .map(
        (stage) =>
          '<option value="' +
          esc(stage) +
          '">' +
          (stage === order.undo_stage
            ? '↶ Hoàn tác: '
            : isCorrection(order, stage)
              ? '↶ Điều chỉnh: '
              : '') +
          esc(data.stages[stage][0]) +
          '</option>',
      )
      .join('');
    if (suggested && allowed.includes(suggested)) targetField.value = suggested;
    onTargetChange();
    moveModal.show();
  }
  function onTargetChange() {
    const undo = selected.undo_stage === targetField.value;
    const correction = isCorrection(selected, targetField.value);
    const cancel = !undo && ['cancelled', 'pickup_cancelled'].includes(targetField.value);
    document.getElementById('reasonLabel').textContent = undo
      ? 'Ghi chú hoàn tác'
      : correction
        ? 'Lý do điều chỉnh ngược (bắt buộc)'
        : cancel
          ? 'Lý do hủy (bắt buộc)'
          : 'Ghi chú';
    document.getElementById('moveNote').required = cancel || correction;
    const locationField = document.getElementById('moveLocation');
    locationField.disabled = undo || correction;
    if (undo || correction) locationField.value = '';
    const path = route(selected.stage, targetField.value);
    const skipped = path?.slice(1, -1) || [];
    document.getElementById('moveHint').textContent = undo
      ? 'Hoàn tác lần kéo Kanban gần nhất về ' +
        data.stages[targetField.value][0] +
        '. Vị trí trước lần kéo sẽ được khôi phục; lịch sử vẫn giữ cả hai thao tác.'
      : correction
        ? 'Điều chỉnh về ' +
          data.stages[targetField.value][0] +
          '. Vị trí đã ghi ở trạng thái đó sẽ được khôi phục nếu có; nếu chưa có, vị trí sẽ để trống. Lịch sử cũ vẫn được giữ.'
        : skipped.length
          ? 'Chuyển tắt từ ' +
            data.stages[selected.stage][0] +
            ' sang ' +
            data.stages[targetField.value][0] +
            '. Bỏ qua ' +
            skipped.map((stage) => data.stages[stage][0]).join(', ') +
            '. Chỉ trạng thái đích được ghi vào lịch sử.'
          : 'Chuyển từ ' +
            data.stages[selected.stage][0] +
            ' sang ' +
            data.stages[targetField.value][0] +
            '. Lịch sử sẽ được lưu vào MySQL.';
  }
  function clearDrag() {
    stopAutoScroll();
    dragged = null;
    board
      .querySelectorAll('.allowed,.disallowed,.drop-hover,.dragging')
      .forEach((el) => el.classList.remove('allowed', 'disallowed', 'drop-hover', 'dragging'));
  }
  board.addEventListener('click', (event) => {
    const button = event.target.closest('.move-card');
    if (!button) return;
    const order = orders.find((o) => o.order_id === Number(button.dataset.id));
    if (order) openMove(order);
  });
  board.addEventListener('dragstart', (event) => {
    const card = event.target.closest('.order-card');
    if (!card || card.getAttribute('draggable') !== 'true') return;
    dragged = orders.find((o) => o.order_id === Number(card.dataset.id));
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', String(dragged.order_id));
    requestAnimationFrame(() => card.classList.add('dragging'));
    board.querySelectorAll('.kanban-column').forEach((column) => {
      column.classList.add(canMoveTo(dragged, column.dataset.stage) ? 'allowed' : 'disallowed');
    });
  });
  board.addEventListener('dragend', clearDrag);
  document.addEventListener('dragover', (event) => {
    if (!dragged) return;
    updateAutoScroll(event);
    const rect = board.getBoundingClientRect();
    if (
      scrollDirection &&
      event.clientX >= rect.left - 35 &&
      event.clientX <= rect.right + 35 &&
      event.clientY >= rect.top - 35 &&
      event.clientY <= rect.bottom + 35
    )
      event.preventDefault();
  });
  document.addEventListener('drop', (event) => {
    if (dragged && !event.target.closest('.kanban-column')) clearDrag();
  });
  window.addEventListener('blur', clearDrag);
  board.addEventListener('dragover', (event) => {
    const column = event.target.closest('.kanban-column');
    if (!dragged || !column || !canMoveTo(dragged, column.dataset.stage)) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    board.querySelectorAll('.drop-hover').forEach((el) => el.classList.remove('drop-hover'));
    column.classList.add('drop-hover');
  });
  board.addEventListener('dragleave', (event) => {
    const column = event.target.closest('.kanban-column');
    if (column && !column.contains(event.relatedTarget)) column.classList.remove('drop-hover');
  });
  board.addEventListener('drop', (event) => {
    const column = event.target.closest('.kanban-column');
    const order = dragged;
    if (!column || !order || !canMoveTo(order, column.dataset.stage)) return;
    event.preventDefault();
    const target = column.dataset.stage;
    clearDrag();
    openMove(order, target);
  });
  targetField.addEventListener('change', onTargetChange);
  dialog.addEventListener('hidden.bs.modal', () => {
    if (!saving) selected = null;
  });
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!selected || saving) return;
    saving = true;
    const button = document.getElementById('saveMove');
    button.disabled = true;
    document.getElementById('moveError').textContent = '';
    const payload = {
      csrf: data.csrf,
      id: selected.order_id,
      target: targetField.value,
      expected_stage: selected.stage,
      expected_event_id: selected.last_event_id,
      location: document.getElementById('moveLocation').value.trim(),
      note: document.getElementById('moveNote').value.trim(),
    };
    try {
      const response = await fetch('bang-trang-thai.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(payload),
      });
      const result = await response.json();
      if (!response.ok) throw new Error(result.error || 'Không thể lưu trạng thái.');
      const undone = selected.undo_stage === payload.target;
      const corrected = isCorrection(selected, payload.target);
      orders = result.orders;
      moveModal.hide();
      selected = null;
      refreshWarehouses();
      render();
      report(
        (undone ? 'Đã hoàn tác ' : corrected ? 'Đã điều chỉnh ' : 'Đã chuyển ') +
          (orders.find((o) => o.order_id === payload.id)?.tracking_code || 'đơn hàng') +
          (undone || corrected ? ' về ' : ' sang ') +
          data.stages[payload.target][0] +
          '.',
      );
    } catch (error) {
      document.getElementById('moveError').textContent = error.message;
      report(error.message, true);
    } finally {
      saving = false;
      button.disabled = false;
    }
  });
  search.addEventListener('input', render);
  warehouse.addEventListener('change', render);
  document.getElementById('clear').addEventListener('click', () => {
    search.value = '';
    warehouse.value = '';
    render();
  });
  async function refresh(force = false) {
    if (
      polling ||
      saving ||
      isMoveOpen() ||
      dragged ||
      document.activeElement === search ||
      (!force && Date.now() - lastInteraction < 3000)
    )
      return;
    polling = true;
    try {
      const response = await fetch('bang-trang-thai.php?api=board', { cache: 'no-store' });
      if (!response.ok) throw new Error('Không tải được dữ liệu.');
      const fresh = (await response.json()).orders;
      if (!isMoveOpen() && !dragged && !saving && (force || Date.now() - lastInteraction >= 3000)) {
        if (JSON.stringify(fresh) !== JSON.stringify(orders)) {
          orders = fresh;
          refreshWarehouses();
          render();
        }
        if (message.textContent === 'Mất kết nối · đang thử lại') report('');
      }
    } catch {
      report('Mất kết nối · đang thử lại', true);
    } finally {
      polling = false;
    }
  }
  document.getElementById('refresh').addEventListener('click', () => refresh(true));
  setInterval(() => {
    if (!document.hidden) refresh();
  }, 15000);
  refreshWarehouses();
  render();
})();
