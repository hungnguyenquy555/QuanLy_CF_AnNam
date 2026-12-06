# Báo cáo module <MÃ> — <Tên module>

- Worker: W-<MÃ> · Giai đoạn: <1/2/3> · Nhánh: feat/domain-<x>
- Lệnh test: `php artisan test tests/Feature/<MÃ>` → <X>/<Y> xanh

## Hạng mục chức năng
| Mã | Trạng thái | File chính | Test |
|---|---|---|---|
| <MÃ>.01 | Xong / Hoãn / Một phần | Services/... | tests/Feature/<MÃ>/...Test.php::test_... |

Hoãn: ghi lý do (theo SRS mục 4 hoặc chờ contract-request nào).

## Quy tắc BR đã áp dụng
- BR-02 tiền: ...
- BR-03 kho: ...
- BR-06 idempotency: ...

## Quyền
Route nào yêu cầu quyền gì; test 403 nằm ở đâu.

## Contract đã yêu cầu thêm
`docs/contract-requests/<MÃ>.md` (nếu có) — trạng thái.

## Rủi ro / điều cần Claude xem kỹ
- ...
