const esc = (value) =>
  String(value ?? '').replace(
    /[&<>"']/g,
    (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c],
  );
const pageUrl = new URL(window.location.href);
if (pageUrl.searchParams.get('new') === '1') {
  const createModal = document.getElementById('createModal');
  if (createModal && window.bootstrap?.Modal) {
    bootstrap.Modal.getOrCreateInstance(createModal).show();
    pageUrl.searchParams.delete('new');
    history.replaceState(null, '', pageUrl.pathname + pageUrl.search + pageUrl.hash);
  }
}
document.addEventListener('submit', (event) => {
  if (event.target.matches('.filter-bar')) {
    event.preventDefault();
    const url = new URL(location.pathname, location.href);
    url.search = new URLSearchParams(new FormData(event.target)).toString();
    changeOrderFilter(url.href);
  }
});
let detailRequest = 0;
const editButton = document.createElement('button');
editButton.type = 'button';
editButton.className = 'btn btn-outline-primary mt-3';
editButton.textContent = 'Chỉnh sửa thông tin';
editButton.setAttribute('data-bs-toggle', 'modal');
editButton.setAttribute('data-bs-target', '#editModal');
document.getElementById('detailBody').after(editButton);
document.getElementById('detailModal').addEventListener('show.bs.modal', async (event) => {
  const order = JSON.parse(event.relatedTarget.dataset.order);
  document.getElementById('trackingLink').href =
    'tra-cuu-don-hang.php?q=DH' + String(order.order_id).padStart(6, '0');
  const statusForm = document.getElementById('statusOrderId').form;
  statusForm.querySelector('[name="location"]').value = '';
  statusForm.querySelector('[name="event_note"]').value = '';
  const request = ++detailRequest;
  const editForm = document.getElementById('editOrderForm');
  const editValues = {
    id: order.order_id,
    expected_stage: order.stage,
    name: order.full_name,
    phone: order.phone,
    address: order.shipping_address,
    sender: order.sender,
    goods: order.goods,
    warehouse: order.warehouse,
    amount: order.total_amount,
    cod: order.cod,
    fee: order.fee,
    note: order.note,
    payer: order.payer,
    service: order.service,
  };
  for (const [key, value] of Object.entries(editValues))
    editForm.elements.namedItem(key).value = value ?? '';
  document.getElementById('editTitle').textContent =
    'Sửa thông tin DH' + String(order.order_id).padStart(6, '0');
  editButton.hidden = ['completed', 'returned', 'cancelled', 'pickup_cancelled'].includes(
    order.stage,
  );
  const edits = document.getElementById('editHistory');
  edits.textContent = 'Đang tải…';
  document.getElementById('detailTitle').textContent =
    'Chi tiết DH' + String(order.order_id).padStart(6, '0');
  const fields = [
    ['Người gửi', order.sender],
    ['Người nhận', order.full_name],
    ['Điện thoại', order.phone],
    ['Địa chỉ', order.shipping_address],
    ['Hàng hóa', order.goods],
    ['Kho', order.warehouse],
    ['Trạng thái', window.opsStages[order.stage]?.[0]],
    ['Dịch vụ', { standard: 'Thông thường', storage: 'Lưu kho' }[order.service] || 'Thông thường'],
    ['Người trả cước', order.payer === 'sender' ? 'Người gửi' : 'Người nhận'],
    ['Thu hộ', Number(order.cod).toLocaleString('vi-VN') + ' đ'],
    ['Tổng cước', Number(order.fee).toLocaleString('vi-VN') + ' đ'],
    ['Ghi chú', order.note],
  ];
  document.getElementById('detailBody').innerHTML = fields
    .map(
      ([label, value]) =>
        '<div><small>' + esc(label) + '</small><strong>' + esc(value || '—') + '</strong></div>',
    )
    .join('');
  document.getElementById('statusOrderId').value = order.order_id;
  const next = window.opsFlows[order.stage] || [];
  document.getElementById('nextStatus').innerHTML = next.length
    ? next
        .map(
          (key) =>
            '<option value="' + esc(key) + '">' + esc(window.opsStages[key][0]) + '</option>',
        )
        .join('')
    : '<option>Đơn đã kết thúc</option>';
  document.getElementById('nextStatus').disabled = !next.length;
  document.getElementById('statusSubmit').disabled = !next.length;
  const history = document.getElementById('history');
  history.textContent = 'Đang tải…';
  try {
    const response = await fetch('?api=history&id=' + order.order_id);
    if (!response.ok) throw Error();
    const events = await response.json();
    if (request !== detailRequest) return;
    history.innerHTML = events.length
      ? events
          .map(
            (item) =>
              '<li>' +
              esc(item.created_at) +
              ' · ' +
              esc(window.opsStages[item.stage]?.[0] || item.stage) +
              (item.location ? '<br>⌖ ' + esc(item.location) : '') +
              (item.note ? '<br>' + esc(item.note) : '') +
              '</li>',
          )
          .join('')
      : '<li>Đơn cũ chưa có lịch sử chi tiết.</li>';
  } catch {
    if (request === detailRequest) history.textContent = 'Không tải được lịch sử.';
  }
  try {
    const response = await fetch('?api=edits&id=' + order.order_id, { cache: 'no-store' });
    if (!response.ok) throw Error();
    const items = await response.json();
    if (request !== detailRequest) return;
    const labels = {
      full_name: 'Người nhận',
      phone: 'Điện thoại',
      shipping_address: 'Địa chỉ nhận',
      sender: 'Người gửi',
      goods: 'Hàng hóa',
      warehouse: 'Kho hàng',
      total_amount: 'Giá trị hàng',
      cod: 'Tiền thu hộ',
      fee: 'Tổng cước',
      note: 'Ghi chú',
      payer: 'Người trả cước',
      service: 'Dịch vụ',
    };
    edits.innerHTML = items.length
      ? items
          .map((item) => {
            const changes = JSON.parse(item.changes_json);
            const details = Object.entries(changes)
              .map(
                ([key, value]) =>
                  '<li>' +
                  esc(labels[key] || key) +
                  ': ' +
                  esc(value.before || '—') +
                  ' → ' +
                  esc(value.after || '—') +
                  '</li>',
              )
              .join('');
            return (
              '<div class="border-bottom py-2"><strong>' +
              esc(item.created_at) +
              ' · ' +
              esc(item.username || 'Admin') +
              '</strong><ul class="mb-0">' +
              details +
              '</ul></div>'
            );
          })
          .join('')
      : 'Chưa có lần chỉnh sửa nào.';
  } catch {
    if (request === detailRequest) edits.textContent = 'Không tải được lịch sử chỉnh sửa.';
  }
});
let polling = false;
let filtering = false;
let filterRequest = 0;
let lastInteraction = 0;
for (const type of ['pointerdown', 'keydown', 'wheel'])
  document.addEventListener(
    type,
    () => {
      lastInteraction = Date.now();
    },
    { passive: true },
  );
let filterInitial = new URLSearchParams(
  new FormData(document.querySelector('.filter-bar')),
).toString();
const busy = () =>
  filtering ||
  Date.now() - lastInteraction < 8000 ||
  document.querySelector('.modal.show') ||
  ['INPUT', 'SELECT', 'TEXTAREA'].includes(document.activeElement.tagName) ||
  new URLSearchParams(new FormData(document.querySelector('.filter-bar'))).toString() !==
    filterInitial;
// Tải HTML theo URL lọc mới, chỉ thay khu vực đơn hàng để trang không tải lại toàn bộ.
async function changeOrderFilter(url, addHistory = true) {
  const request = ++filterRequest;
  filtering = true;
  const panel = document.querySelector('.ops-panel');
  panel.setAttribute('aria-busy', 'true');
  const oldScrollY = window.scrollY;
  try {
    const response = await fetch(url, { headers: { Accept: 'text/html' }, cache: 'no-store' });
    if (!response.ok) throw new Error('Không tải được danh sách đơn hàng.');
    const html = await response.text();
    if (request !== filterRequest) return;
    const nextPage = new DOMParser().parseFromString(html, 'text/html');
    const nextPanel = nextPage.querySelector('.ops-panel');
    if (!nextPanel) {
      location.assign(response.url);
      return;
    }
    panel.replaceWith(nextPanel); // Biểu đồ và bảng đơn đều nhận HTML đã được PHP tính lại.
    document.body.dataset.revision = nextPage.body.dataset.revision || '';
    filterInitial = new URLSearchParams(
      new FormData(nextPanel.querySelector('.filter-bar')),
    ).toString();
    if (addHistory) history.pushState(null, '', url);
    window.scrollTo(0, oldScrollY);
  } catch (error) {
    if (request !== filterRequest) return;
    if (addHistory) location.assign(url);
    else location.reload();
  } finally {
    if (request === filterRequest) filtering = false;
    panel.removeAttribute('aria-busy');
  }
}
// Bấm vào thanh màu hoặc chú giải: lấy href do PHP tạo rồi gọi hàm lọc ở trên.
document.addEventListener('click', (event) => {
  const link = event.target.closest(
    '.chart-panel a, .filter-bar a, .table-footer a',
  );
  if (
    !link ||
    event.defaultPrevented ||
    event.button !== 0 ||
    event.metaKey ||
    event.ctrlKey ||
    event.shiftKey ||
    event.altKey
  )
    return;
  event.preventDefault();
  changeOrderFilter(link.href);
});
window.addEventListener('popstate', () => changeOrderFilter(location.href, false));
setInterval(async () => {
  if (polling || document.hidden || busy()) return;
  polling = true;
  try {
    const response = await fetch('?api=revision', { cache: 'no-store' });
    if (!response.ok) throw Error();
    const data = await response.json();
    if (busy()) return;
    if (data.revision !== document.body.dataset.revision) {
      location.reload();
      return;
    }
  } catch {
    /* Keep the current list while the connection is unavailable. */
  } finally {
    polling = false;
  }
}, 15000);
