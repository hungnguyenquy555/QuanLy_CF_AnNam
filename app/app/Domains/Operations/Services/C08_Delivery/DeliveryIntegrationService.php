<?php

namespace App\Domains\Operations\Services\C08_Delivery;

use App\Domains\Shared\AuditService;
use App\Domains\Shared\IdempotencyService;
use App\Domains\Shared\OutboxService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * C08.11 — Tích hợp đơn vị vận chuyển có API (system_integrations kind = 'delivery_provider'),
 * bảo vệ secret (không lộ API key ra view/JSON), tạo vận đơn, ánh xạ trạng thái và retry qua OutboxService.
 */
final class DeliveryIntegrationService
{
    public const KIND = 'delivery_provider';

    /**
     * @var array<string, string>
     */
    public const PROVIDER_LABELS = [
        'ahamove' => 'Ahamove',
        'grab_express' => 'GrabExpress',
        'ghn' => 'Giao Hàng Nhanh (GHN)',
        'lalamove' => 'Lalamove',
        'custom' => 'Đơn vị vận chuyển tùy chỉnh',
    ];

    /**
     * @var array<string, string>
     */
    public const DEFAULT_STATUS_MAP = [
        'ASSIGNED' => 'waiting',
        'ACCEPTED' => 'waiting',
        'PICKING' => 'waiting',
        'PICKED_UP' => 'dispatched',
        'IN_TRANSIT' => 'dispatched',
        'DELIVERING' => 'dispatched',
        'DELIVERED' => 'delivered',
        'COMPLETED' => 'delivered',
        'FAILED' => 'failed',
        'CANCELLED' => 'failed',
        'RETURNED' => 'returned',
    ];

    /**
     * Danh sách cấu hình đơn vị vận chuyển đã che secret.
     *
     * @return Collection<int, object>
     */
    public function listProviders(bool $onlyActive = false): Collection
    {
        return DB::table('system_integrations')
            ->where('kind', self::KIND)
            ->when($onlyActive, fn ($q) => $q->where('active', true))
            ->orderByDesc('active')
            ->orderBy('name')
            ->get()
            ->map(fn (object $row): object => $this->sanitizeIntegration($row));
    }

    /**
     * Hàng đợi retry sự kiện vận đơn trong outbox_events.
     *
     * @return Collection<int, object>
     */
    public function listRetryQueue(): Collection
    {
        return DB::table('outbox_events')
            ->where('aggregate_type', 'delivery')
            ->whereIn('event_type', ['delivery.provider_retry', 'delivery.shipment_created', 'delivery.provider_status_synced'])
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(function (object $row): object {
                $payload = json_decode((string) ($row->payload ?? '{}'), true) ?: [];

                return (object) [
                    'id' => (int) $row->id,
                    'event_uuid' => (string) $row->event_uuid,
                    'event_type' => (string) $row->event_type,
                    'aggregate_id' => (int) $row->aggregate_id,
                    'status' => (string) $row->status,
                    'attempts' => (int) $row->attempts,
                    'last_error' => $row->last_error,
                    'payload' => $payload,
                    'processed_at' => $row->processed_at,
                    'created_at' => $row->created_at,
                ];
            });
    }

    /**
     * Lưu hoặc cập nhật cấu hình đơn vị vận chuyển, mã hóa & che secret.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveProvider(array $data): object
    {
        return DB::transaction(function () use ($data): object {
            $name = trim((string) $data['name']);
            $existing = DB::table('system_integrations')
                ->where('kind', self::KIND)
                ->where('name', $name)
                ->lockForUpdate()
                ->first();

            $existingConfig = $existing ? (json_decode((string) ($existing->config ?? '{}'), true) ?: []) : [];

            $rawSecret = trim((string) ($data['api_key'] ?? $data['secret'] ?? ''));
            $secretEncrypted = $existingConfig['secret_encrypted'] ?? null;
            $secretMasked = $existingConfig['secret_masked'] ?? null;
            if ($rawSecret !== '') {
                $secretEncrypted = Crypt::encryptString($rawSecret);
                $secretMasked = $this->maskSecret($rawSecret);
            }

            $statusMap = $existingConfig['status_mapping'] ?? self::DEFAULT_STATUS_MAP;
            if (! empty($data['status_mapping']) && is_array($data['status_mapping'])) {
                $cleanedMap = [];
                foreach ($data['status_mapping'] as $ext => $internal) {
                    $extKey = strtoupper(trim((string) $ext));
                    if ($extKey !== '' && in_array($internal, ['waiting', 'dispatched', 'delivered', 'failed', 'returned'], true)) {
                        $cleanedMap[$extKey] = $internal;
                    }
                }
                if ($cleanedMap !== []) {
                    $statusMap = array_merge($statusMap, $cleanedMap);
                }
            }

            $config = [
                'provider_code' => (string) ($data['provider_code'] ?? ($existingConfig['provider_code'] ?? 'custom')),
                'endpoint' => trim((string) ($data['endpoint'] ?? ($existingConfig['endpoint'] ?? ''))),
                'mode' => (string) ($data['mode'] ?? ($existingConfig['mode'] ?? 'sandbox')),
                'timeout_seconds' => max(1, min(60, (int) ($data['timeout_seconds'] ?? ($existingConfig['timeout_seconds'] ?? 10)))),
                'status_mapping' => $statusMap,
                'secret_masked' => $secretMasked,
                'secret_encrypted' => $secretEncrypted,
            ];

            $active = array_key_exists('active', $data) ? (bool) $data['active'] : true;

            if ($existing) {
                DB::table('system_integrations')->where('id', $existing->id)->update([
                    'config' => json_encode($config, JSON_UNESCAPED_UNICODE),
                    'active' => $active,
                    'last_status' => 'configured',
                    'updated_at' => now(),
                ]);
                $id = (int) $existing->id;
            } else {
                $id = (int) DB::table('system_integrations')->insertGetId([
                    'kind' => self::KIND,
                    'name' => $name,
                    'config' => json_encode($config, JSON_UNESCAPED_UNICODE),
                    'active' => $active,
                    'last_status' => 'configured',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            AuditService::record(
                $existing ? 'c08.integration.updated' : 'c08.integration.created',
                'system_integration',
                $id,
                [
                    'kind' => self::KIND,
                    'name' => $name,
                    'provider_code' => $config['provider_code'],
                    'mode' => $config['mode'],
                    'active' => $active,
                    'has_secret' => $secretEncrypted !== null,
                ]
            );

            return $this->sanitizeIntegration(DB::table('system_integrations')->find($id));
        }, 3);
    }

    /**
     * Tạo vận đơn qua adapter ĐVVC; nếu lỗi mạng/API thì đưa vào hàng đợi retry qua OutboxService.
     *
     * @return array<string, mixed>
     */
    public function createShipment(int $deliveryId, int $integrationId, string $idempotencyKey, bool $simulateFailure = false): array
    {
        return IdempotencyService::run(
            'c08.shipment.create',
            $idempotencyKey,
            ['delivery_id' => $deliveryId, 'integration_id' => $integrationId, 'simulate_failure' => $simulateFailure],
            function () use ($deliveryId, $integrationId, $simulateFailure): array {
                $delivery = DB::table('deliveries')->where('id', $deliveryId)->lockForUpdate()->first();
                abort_unless($delivery !== null, 404, 'Không tìm thấy đơn giao hàng.');
                $order = DB::table('orders')->where('id', $delivery->order_id)->lockForUpdate()->first();
                abort_unless($order !== null && $order->status === 'open', 409, 'Đơn hàng đã đóng, không thể tạo vận đơn.');
                abort_unless(in_array($delivery->status, ['waiting', 'failed'], true), 409, 'Chỉ tạo vận đơn cho đơn đang chờ lấy hoặc giao lại.');

                $integration = DB::table('system_integrations')
                    ->where('id', $integrationId)
                    ->where('kind', self::KIND)
                    ->where('active', true)
                    ->lockForUpdate()
                    ->first();
                abort_unless($integration !== null, 409, 'Đơn vị vận chuyển chưa kích hoạt hoặc không tồn tại.');

                $config = json_decode((string) ($integration->config ?? '{}'), true) ?: [];
                $meta = $this->getDeliveryMeta($deliveryId);

                $dispatchResult = $this->callProviderAdapter($integration, $config, $delivery, $order, $simulateFailure);

                if ($dispatchResult['ok']) {
                    $meta = array_merge($meta, [
                        'provider_integration_id' => (int) $integration->id,
                        'provider_name' => (string) $integration->name,
                        'provider_code' => (string) ($config['provider_code'] ?? 'custom'),
                        'tracking_code' => $dispatchResult['tracking_code'],
                        'external_status' => $dispatchResult['external_status'],
                        'sync_status' => 'synced',
                        'last_error' => null,
                        'assigned_at' => $meta['assigned_at'] ?? now()->toIso8601String(),
                    ]);
                    $this->saveDeliveryMeta($deliveryId, $meta);

                    DB::table('system_integrations')->where('id', $integration->id)->update([
                        'last_synced_at' => now(),
                        'last_status' => 'ok',
                        'last_error' => null,
                        'updated_at' => now(),
                    ]);

                    $eventUuid = OutboxService::publish('delivery.shipment_created', 'delivery', $deliveryId, [
                        'delivery_id' => $deliveryId,
                        'order_id' => (int) $order->id,
                        'integration_id' => (int) $integration->id,
                        'tracking_code' => $dispatchResult['tracking_code'],
                        'external_status' => $dispatchResult['external_status'],
                    ], $order->branch_id ? (int) $order->branch_id : null);

                    DB::table('outbox_events')->where('event_uuid', $eventUuid)->update([
                        'status' => 'processed',
                        'processed_at' => now(),
                        'updated_at' => now(),
                    ]);

                    AuditService::record('c08.delivery.shipment_created', 'delivery', $deliveryId, [
                        'integration_id' => (int) $integration->id,
                        'tracking_code' => $dispatchResult['tracking_code'],
                    ]);

                    return [
                        'resource_type' => 'delivery',
                        'resource_id' => $deliveryId,
                        'ok' => true,
                        'tracking_code' => $dispatchResult['tracking_code'],
                        'external_status' => $dispatchResult['external_status'],
                        'sync_status' => 'synced',
                        'message' => 'Đã tạo vận đơn '.$dispatchResult['tracking_code'].' qua '.$integration->name.'.',
                    ];
                }

                $errorMsg = (string) ($dispatchResult['error'] ?? 'Lỗi kết nối đơn vị vận chuyển.');
                $retryCount = (int) ($meta['retry_count'] ?? 0) + 1;
                $meta = array_merge($meta, [
                    'provider_integration_id' => (int) $integration->id,
                    'provider_name' => (string) $integration->name,
                    'provider_code' => (string) ($config['provider_code'] ?? 'custom'),
                    'sync_status' => 'retry_pending',
                    'retry_count' => $retryCount,
                    'last_error' => $errorMsg,
                    'assigned_at' => $meta['assigned_at'] ?? now()->toIso8601String(),
                ]);
                $this->saveDeliveryMeta($deliveryId, $meta);

                DB::table('system_integrations')->where('id', $integration->id)->update([
                    'last_synced_at' => now(),
                    'last_status' => 'error',
                    'last_error' => mb_substr($errorMsg, 0, 500),
                    'updated_at' => now(),
                ]);

                $eventUuid = OutboxService::publish('delivery.provider_retry', 'delivery', $deliveryId, [
                    'delivery_id' => $deliveryId,
                    'order_id' => (int) $order->id,
                    'integration_id' => (int) $integration->id,
                    'action' => 'create_shipment',
                    'error' => $errorMsg,
                ], $order->branch_id ? (int) $order->branch_id : null);

                DB::table('outbox_events')->where('event_uuid', $eventUuid)->update([
                    'attempts' => 1,
                    'last_error' => mb_substr($errorMsg, 0, 500),
                    'available_at' => now()->addMinutes(5),
                    'updated_at' => now(),
                ]);

                AuditService::record('c08.delivery.shipment_retry_queued', 'delivery', $deliveryId, [
                    'integration_id' => (int) $integration->id,
                    'event_uuid' => $eventUuid,
                    'error' => $errorMsg,
                ]);

                return [
                    'resource_type' => 'delivery',
                    'resource_id' => $deliveryId,
                    'ok' => false,
                    'tracking_code' => null,
                    'sync_status' => 'retry_pending',
                    'outbox_event_uuid' => $eventUuid,
                    'message' => 'Gửi ĐVVC thất bại, đã đưa vào hàng đợi retry: '.$errorMsg,
                ];
            }
        );
    }

    /**
     * Thử gửi lại một sự kiện outbox vận chuyển bị lỗi.
     *
     * @return array<string, mixed>
     */
    public function retryOutbox(int $outboxId): array
    {
        return DB::transaction(function () use ($outboxId): array {
            $event = DB::table('outbox_events')
                ->where('id', $outboxId)
                ->where('aggregate_type', 'delivery')
                ->lockForUpdate()
                ->first();
            abort_unless($event !== null, 404, 'Không tìm thấy sự kiện hàng đợi giao hàng.');
            abort_if($event->status === 'processed', 409, 'Sự kiện này đã được xử lý thành công trước đó.');

            $payload = json_decode((string) ($event->payload ?? '{}'), true) ?: [];
            $deliveryId = (int) ($payload['delivery_id'] ?? $event->aggregate_id);
            $integrationId = (int) ($payload['integration_id'] ?? 0);

            $delivery = DB::table('deliveries')->where('id', $deliveryId)->lockForUpdate()->first();
            abort_unless($delivery !== null, 404, 'Không tìm thấy đơn giao hàng liên quan.');
            $order = DB::table('orders')->where('id', $delivery->order_id)->first();
            $integration = DB::table('system_integrations')->where('id', $integrationId)->where('kind', self::KIND)->first();
            abort_unless($integration !== null && (bool) $integration->active, 409, 'Đơn vị vận chuyển không còn hoạt động.');

            $config = json_decode((string) ($integration->config ?? '{}'), true) ?: [];
            $result = $this->callProviderAdapter($integration, $config, $delivery, $order, false);
            $attempts = (int) $event->attempts + 1;

            if ($result['ok']) {
                DB::table('outbox_events')->where('id', $outboxId)->update([
                    'status' => 'processed',
                    'attempts' => $attempts,
                    'processed_at' => now(),
                    'last_error' => null,
                    'updated_at' => now(),
                ]);

                $meta = $this->getDeliveryMeta($deliveryId);
                $meta = array_merge($meta, [
                    'tracking_code' => $result['tracking_code'],
                    'external_status' => $result['external_status'],
                    'sync_status' => 'synced',
                    'last_error' => null,
                ]);
                $this->saveDeliveryMeta($deliveryId, $meta);

                DB::table('system_integrations')->where('id', $integration->id)->update([
                    'last_synced_at' => now(),
                    'last_status' => 'ok',
                    'last_error' => null,
                    'updated_at' => now(),
                ]);

                AuditService::record('c08.integration.retry_succeeded', 'delivery', $deliveryId, [
                    'outbox_id' => $outboxId,
                    'tracking_code' => $result['tracking_code'],
                    'attempts' => $attempts,
                ]);

                return [
                    'ok' => true,
                    'tracking_code' => $result['tracking_code'],
                    'attempts' => $attempts,
                    'message' => 'Đã retry thành công, mã vận đơn: '.$result['tracking_code'].'.',
                ];
            }

            $errorMsg = (string) ($result['error'] ?? 'Lỗi kết nối ĐVVC.');
            DB::table('outbox_events')->where('id', $outboxId)->update([
                'attempts' => $attempts,
                'last_error' => mb_substr($errorMsg, 0, 500),
                'available_at' => now()->addMinutes(5),
                'updated_at' => now(),
            ]);

            return [
                'ok' => false,
                'attempts' => $attempts,
                'message' => 'Retry chưa thành công: '.$errorMsg,
            ];
        }, 3);
    }

    /**
     * Ánh xạ trạng thái từ ĐVVC ngoài sang trạng thái giao hàng nội bộ (waiting|dispatched|delivered|failed|returned).
     */
    public function mapExternalStatus(int $integrationId, string $externalStatus): string
    {
        $integration = DB::table('system_integrations')->where('id', $integrationId)->where('kind', self::KIND)->first();
        abort_unless($integration !== null, 404, 'Không tìm thấy đơn vị vận chuyển.');

        $config = json_decode((string) ($integration->config ?? '{}'), true) ?: [];
        $customMap = is_array($config['status_mapping'] ?? null) ? $config['status_mapping'] : [];
        $mergedMap = array_merge(self::DEFAULT_STATUS_MAP, $customMap);
        $key = strtoupper(trim($externalStatus));

        $mapped = $mergedMap[$key] ?? null;
        abort_unless($mapped !== null && in_array($mapped, ['waiting', 'dispatched', 'delivered', 'failed', 'returned'], true), 422, 'Không thể ánh xạ trạng thái "'.$externalStatus.'" từ ĐVVC.');

        return $mapped;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDeliveryMeta(int $deliveryId): array
    {
        $raw = DB::table('settings')->where('key', 'c08.delivery_meta.'.$deliveryId)->value('value');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function saveDeliveryMeta(int $deliveryId, array $meta): void
    {
        DB::table('settings')->updateOrInsert(
            ['key' => 'c08.delivery_meta.'.$deliveryId],
            [
                'value' => json_encode($meta, JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{ok: bool, tracking_code?: string, external_status?: string, error?: string}
     */
    private function callProviderAdapter(object $integration, array $config, object $delivery, ?object $order, bool $simulateFailure): array
    {
        if ($simulateFailure) {
            return ['ok' => false, 'error' => 'Mô phỏng lỗi phản hồi từ cổng ĐVVC '.$integration->name.'.'];
        }

        $mode = (string) ($config['mode'] ?? 'sandbox');
        $endpoint = trim((string) ($config['endpoint'] ?? ''));

        if ($mode === 'http' && $endpoint !== '') {
            $token = null;
            if (! empty($config['secret_encrypted'])) {
                try {
                    $token = Crypt::decryptString((string) $config['secret_encrypted']);
                } catch (\Throwable) {
                    $token = null;
                }
            }

            try {
                $req = Http::timeout((int) ($config['timeout_seconds'] ?? 10))->acceptJson();
                if ($token !== null && $token !== '') {
                    $req = $req->withToken($token);
                }

                $response = $req->post($endpoint, [
                    'delivery_id' => (int) $delivery->id,
                    'order_id' => (int) $delivery->order_id,
                    'order_code' => $order?->order_code ?? ('#'.$delivery->order_id),
                    'recipient' => $delivery->recipient,
                    'phone' => $delivery->phone,
                    'address' => $delivery->address,
                ]);

                if ($response->successful()) {
                    $body = $response->json();

                    return [
                        'ok' => true,
                        'tracking_code' => (string) ($body['tracking_code'] ?? (strtoupper((string) ($config['provider_code'] ?? 'EXT')).'-'.$delivery->id.'-'.strtoupper(Str::random(5)))),
                        'external_status' => strtoupper((string) ($body['status'] ?? 'ACCEPTED')),
                    ];
                }

                return [
                    'ok' => false,
                    'error' => 'HTTP '.$response->status().' từ '.$integration->name,
                ];
            } catch (\Throwable $e) {
                return [
                    'ok' => false,
                    'error' => 'Không thể kết nối ĐVVC: '.mb_substr($e->getMessage(), 0, 180),
                ];
            }
        }

        $prefix = strtoupper((string) ($config['provider_code'] ?? 'DLV'));

        return [
            'ok' => true,
            'tracking_code' => $prefix.'-'.$delivery->id.'-'.strtoupper(Str::random(6)),
            'external_status' => 'ACCEPTED',
        ];
    }

    /**
     * Loại bỏ hoàn toàn secret thô trước khi trả ra controller/view/JSON.
     */
    public function sanitizeIntegration(object $row): object
    {
        $config = json_decode((string) ($row->config ?? '{}'), true) ?: [];

        return (object) [
            'id' => (int) $row->id,
            'kind' => (string) $row->kind,
            'name' => (string) $row->name,
            'active' => (bool) $row->active,
            'provider_code' => (string) ($config['provider_code'] ?? 'custom'),
            'provider_label' => self::PROVIDER_LABELS[$config['provider_code'] ?? 'custom'] ?? (string) $row->name,
            'endpoint' => (string) ($config['endpoint'] ?? ''),
            'mode' => (string) ($config['mode'] ?? 'sandbox'),
            'timeout_seconds' => (int) ($config['timeout_seconds'] ?? 10),
            'status_mapping' => is_array($config['status_mapping'] ?? null) ? $config['status_mapping'] : self::DEFAULT_STATUS_MAP,
            'has_secret' => ! empty($config['secret_encrypted']),
            'secret_masked' => $config['secret_masked'] ?? null,
            'last_synced_at' => $row->last_synced_at ?? null,
            'last_status' => $row->last_status ?? null,
            'last_error' => $row->last_error ?? null,
        ];
    }

    private function maskSecret(string $secret): string
    {
        $len = mb_strlen($secret);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return str_repeat('*', min(12, $len - 4)).mb_substr($secret, -4);
    }
}
