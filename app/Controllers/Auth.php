<?php

namespace App\Controllers;

use App\Models\UserModel;

class Auth extends BaseController
{
    public function login()
    {
        $rules = [
            'username' => 'required|max_length[50]',
            'password' => 'required|max_length[255]',
        ];

        if (! $this->validate($rules)) {
            return redirect()->to(site_url('/'))->withInput()->with('error', 'Enter your username and password.');
        }

        $user = (new UserModel())->attemptLogin(
            (string) $this->request->getPost('username'),
            (string) $this->request->getPost('password')
        );

        if ($user === null) {
            return redirect()->to(site_url('/'))->withInput()->with('error', 'Invalid username or password.');
        }

        session()->regenerate(true);
        session()->set([
            'user_id'  => $user['id'],
            'username' => $user['username'],
            'name'     => $user['name'] ?: $user['username'],
            'role'     => $user['role'],
        ]);

        return redirect()->to(site_url('dashboard'));
    }

    public function logout()
    {
        session()->destroy();

        return redirect()->to(site_url('/'));
    }
}
