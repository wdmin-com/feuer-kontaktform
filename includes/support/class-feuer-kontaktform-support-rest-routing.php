<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * REST route to move a ticket to another department (namespace feuer-kontaktform/v1).
 * Only administrators may move tickets.
 */
final class Feuer_Kontaktform_Support_Rest_Routing
{
    public function __construct(
        private Feuer_Kontaktform_Support_Rest $rest,
        private Feuer_Kontaktform_Support_Access $access,
        private Feuer_Kontaktform_Support_Routing $routing
    ) {
    }

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes(): void
    {
        register_rest_route(Feuer_Kontaktform_Support_Rest::REST_NAMESPACE, '/tickets/(?P<id>\d+)/department', [
            'methods' => 'POST',
            'callback' => [$this, 'move'],
            'permission_callback' => fn (): bool => $this->access->is_admin(),
            'args' => [
                'id' => ['type' => 'integer', 'minimum' => 1, 'required' => true],
                'department_id' => ['type' => 'integer', 'minimum' => 0, 'required' => true],
            ],
        ]);
    }

    /** @return WP_REST_Response|WP_Error */
    public function move(WP_REST_Request $request)
    {
        $result = $this->routing->move((int) $request['id'], (int) $request['department_id'], get_current_user_id());
        if (! $result['success']) {
            $status = match ($result['code']) {
                'not_found' => 404,
                'not_allowed' => 409,
                'invalid_department' => 400,
                default => 500,
            };
            return new WP_Error('feuer_routing_' . $result['code'], $result['message'], ['status' => $status]);
        }

        $response = $this->rest->get_ticket($request);
        if ($response instanceof WP_REST_Response) {
            $response->header('X-FK-Notice', rawurlencode($result['message']));
            $data = $response->get_data();
            $data['routing'] = ['message' => $result['message'], 'notified' => $result['notified']];
            $response->set_data($data);
        }
        return $response;
    }
}
