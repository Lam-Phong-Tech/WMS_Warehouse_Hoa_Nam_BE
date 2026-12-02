# In tem QR A4 qua máy in kho

Màn **Nhập kho → Tạo mã QR** lấy máy in từ danh mục cấu hình hệ thống. Nhân viên chọn máy in trong bản xem trước và gửi lệnh trực tiếp. Sau khi kiểm đủ tem trên giấy, chọn **Xác nhận đã in** để cập nhật trạng thái trên danh sách.

## Kết nối hàng đợi in

Nếu dịch vụ in hiện tại đã đọc được mẫu `INBOUND_QR_A4`, quản trị viên có thể bật `supports_inbound_qr_a4` trên cấu hình máy đó. Nếu máy đang dùng dịch vụ chỉ in nhãn xuất kho, giữ `agent_endpoint` của dịch vụ cũ và đặt `inbound_qr_agent_endpoint` riêng cho tem QR.

Agent đi kèm chuyển dữ liệu sang PDF A4 và gửi tới hàng đợi máy in đã cài trên hệ điều hành. Dùng CUPS (`lp`) hoặc SumatraPDF trên Windows. Cài thư viện bằng `python -m pip install -r tools/printing/requirements.txt`.

1. Tạo file JSON ánh xạ mã máy in WMS sang tên hàng đợi, ví dụ `{"PRINTER-A4":"Hoa Nam A4"}`. Cấu hình cố định khổ A4 ở hàng đợi.
2. Đặt biến môi trường `INBOUND_QR_AGENT_TOKEN` bằng một bí mật ngẫu nhiên dài ít nhất 24 ký tự. Chạy `python tools/printing/inbound_qr_agent.py --printer-map printers.json --state jobs.sqlite`. Trên Windows, thêm `--sumatra "C:/Program Files/SumatraPDF/SumatraPDF.exe"`. Dùng tệp SQLite bền vững khi khởi động lại.
3. Đặt agent sau HTTPS trên mạng riêng hoặc đường truyền chỉ backend được phép truy cập. Giữ mặc định bind loopback nếu reverse proxy đang chạy cùng máy. Trên backend đặt `INBOUND_QR_AGENT_ENDPOINT` là URL HTTPS đầy đủ kết thúc bằng `/print` và `INBOUND_QR_AGENT_TOKEN` trùng agent. Backend chỉ gửi token tới URL khớp chính xác.
4. Quản trị viên cập nhật cấu hình qua `PATCH /api/v1/printer-configs/{id}` với `{"supports_inbound_qr_a4":true,"inbound_qr_agent_endpoint":"<URL HTTPS của agent>/print"}`.
5. Kiểm một tem và một lô nhiều trang trên chính máy in. Quét lại tem sau khi in và giữ tỉ lệ 100%. Phần mềm chỉ nhận xác nhận gửi tới hàng đợi. Nhân viên xác nhận tem giấy từ màn xem trước.

## Giao tiếp với dịch vụ in

Backend gửi `POST` JSON gồm `printer_code`, `label_size: "A4"`, `request_id`, `job_id` và `label`. Header `Idempotency-Key` có giá trị bằng `job_id`. `label` chứa `template: "INBOUND_QR_A4"`, `columns`, `rows` và `pages`. Mỗi phần tử của `pages` là danh sách tem theo thứ tự đọc, với `id`, `label_type`, `sku_code`, `item_code`, `serial` và `payload`. Các lưới A4 được hỗ trợ là 2×3, 3×5 và 4×6.

Trả HTTP 2xx với `{"success":true,"job_id":"<job_id>"}` sau khi đã gửi lệnh tới hàng đợi. Chỉ trả `{"success":false,"job_id":"<job_id>"}` khi biết chắc lệnh đã bị từ chối trước khi vào hàng đợi. Khi chưa đủ thông tin, giữ trạng thái chưa xác định để người vận hành kiểm tra máy in. Agent từ chối gửi lại cùng `job_id` trong mọi tình huống, và có thể trả lại kết quả đã chấp nhận trước đó.
