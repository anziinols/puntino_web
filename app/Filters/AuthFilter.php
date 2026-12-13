<?php

namespace App\Filters;

use App\Models\UserModel;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

class AuthFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $userId = session()->get('user_id');
        $user   = $userId ? (new UserModel())->find($userId) : null;

        // Signed out, deleted or deactivated: end the session
        if ($user === null || ! $user['is_active']) {
            if ($userId) {
                session()->remove(['user_id', 'username', 'name', 'role']);
            }

            return redirect()->to(site_url('/'))->with('error', 'Please sign in to continue.');
        }

        // Keep session in step with the database (role/name changes apply immediately)
        session()->set([
            'name' => $user['name'] ?: $user['username'],
            'role' => $user['role'],
        ]);
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}
