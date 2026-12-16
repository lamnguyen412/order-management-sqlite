# Bản dự phòng SQLite — Đơn Hàng 360

Đây là **bản sao độc lập** của website. Thư mục `D:\order-management` là bản chính MySQL và không bị thay đổi. Bản này dùng SQLite, có sẵn dữ liệu đơn hàng và PHP chạy trên Windows, nên **không cần XAMPP hoặc MySQL**.

## Chạy tại máy trường

1. Tải toàn bộ thư mục `order-management-sqlite` (hoặc tải ZIP từ GitHub rồi giải nén). Đừng chỉ tải riêng file `.bat`.
2. Nhấp đúp `chay-web.bat`. Giữ cửa sổ dòng lệnh mở trong lúc dùng website.
3. Trình duyệt tự mở tại `http://127.0.0.1:<cổng tự chọn>/`. Nếu chưa mở, chép địa chỉ được in trong cửa sổ dòng lệnh vào trình duyệt.
4. Đăng nhập quản trị: `admin` / `admin`. Đây là mật khẩu demo, không dùng cho website công khai.
5. Đóng cửa sổ dòng lệnh hoặc nhấn `Ctrl+C` để dừng web.

Tệp `du-lieu/don-hang.sqlite` chứa 110 đơn và các dữ liệu liên quan từ bản MySQL lúc chuyển đổi. Những thay đổi thực hiện ở bản dự phòng chỉ ghi vào tệp SQLite này, **không đồng bộ** với MySQL trên máy chính.

PHP chạy trực tiếp từ thư mục `php/`. Máy trường cần Windows 64-bit và Microsoft Visual C++ Redistributable v14 (thường đã có nếu XAMPP/PHP hoạt động). Nếu máy trường chặn chạy `.bat` hoặc `php.exe`, hãy nhờ quản trị viên phòng máy cho phép; không cần dừng hay chiếm cổng Apache/MySQL.

Tệp SQLite nằm ngoài thư mục `web/` nên không thể tải qua HTTP. Server chỉ lắng nghe trên `127.0.0.1`, phù hợp để demo tại máy đang chạy, không dành cho truy cập công khai từ Internet.

`cong-cu/tao-du-lieu-sqlite.php` chỉ dùng trên **máy nguồn có MySQL** nếu muốn tạo lại bản SQLite từ cơ sở dữ liệu gốc. Không cần chạy công cụ này ở trường.
