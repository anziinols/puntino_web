<?php

namespace App\Controllers;

use App\Models\UserModel;

/**
 * The signed-in user's own profile (protected by the 'auth' filter in Routes.php).
 */
class Profile extends BaseController
{
    protected UserModel $model;

    public function __construct()
    {
        $this->model = new UserModel();
    }

    // GET profile
    public function index()
    {
        return view('profile_edit_form', [
            'user'  => $this->model->find($this->userId()),
            'roles' => UserModel::ROLES,
        ]);
    }

    // PUT profile
    public function update()
    {
        $id = $this->userId();

        $rules = [
            'name'     => ['label' => 'Full name', 'rules' => 'required|max_length[100]'],
            'username' => [
                'label'  => 'Username',
                'rules'  => "required|min_length[3]|max_length[50]|alpha_dash|is_unique[users.username,id,{$id}]",
                'errors' => ['is_unique' => 'That username is already taken.'],
            ],
        ];

        if (! $this->validate($rules)) {
            return redirect()->to(site_url('profile'))->withInput()->with('profile_errors', $this->validator->getErrors());
        }

        $this->model->update($id, [
            'name'     => trim((string) $this->request->getPost('name')),
            'username' => trim((string) $this->request->getPost('username')),
        ]);

        return redirect()->to(site_url('profile'))->with('success', 'Profile updated.');
    }

    // PUT profile/password
    public function password()
    {
        $rules = [
            'current_password' => ['label' => 'Current password', 'rules' => 'required'],
            'new_password'     => ['label' => 'New password', 'rules' => 'required|min_length[6]|max_length[72]'],
            'new_password_confirm' => [
                'label'  => 'Confirm new password',
                'rules'  => 'required|matches[new_password]',
                'errors' => ['matches' => 'Passwords do not match.'],
            ],
        ];

        if (! $this->validate($rules)) {
            return redirect()->to(site_url('profile'))->with('password_errors', $this->validator->getErrors());
        }

        $user = $this->model->find($this->userId());

        if (! password_verify((string) $this->request->getPost('current_password'), $user['password_hash'])) {
            return redirect()->to(site_url('profile'))->with('password_errors', ['current_password' => 'Current password is incorrect.']);
        }

        $this->model->update($user['id'], [
            'password_hash' => password_hash((string) $this->request->getPost('new_password'), PASSWORD_DEFAULT),
        ]);

        session()->regenerate(true);

        return redirect()->to(site_url('profile'))->with('success', 'Password changed.');
    }

    private function userId(): string
    {
        return (string) session()->get('user_id');
    }
}
