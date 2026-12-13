<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Models\UserModel;
use CodeIgniter\Exceptions\PageNotFoundException;

/**
 * Users management (admin only — protected by the 'auth' + 'admin' filters in Routes.php).
 */
class Users extends BaseController
{
    protected UserModel $model;

    public function __construct()
    {
        $this->model = new UserModel();
    }

    // GET admin/users
    public function index()
    {
        return view('admin_users_list', [
            'users'         => $this->model->orderBy('username')->findAll(),
            'roles'         => UserModel::ROLES,
            'currentUserId' => (string) session()->get('user_id'),
        ]);
    }

    // GET admin/users/new
    public function new()
    {
        return view('admin_users_create', ['roles' => UserModel::ROLES]);
    }

    // POST admin/users
    public function create()
    {
        if (! $this->validate($this->rules())) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $this->model->insert([
            'name'          => trim((string) $this->request->getPost('name')),
            'username'      => trim((string) $this->request->getPost('username')),
            'role'          => $this->request->getPost('role'),
            'is_active'     => $this->request->getPost('is_active') ? 1 : 0,
            'password_hash' => password_hash((string) $this->request->getPost('password'), PASSWORD_DEFAULT),
        ]);

        return redirect()->to(site_url('admin/users'))->with('success', 'User created.');
    }

    // GET admin/users/{id}/edit
    public function edit(string $id)
    {
        return view('admin_users_edit', [
            'user'   => $this->findOr404($id),
            'roles'  => UserModel::ROLES,
            'isSelf' => $id === (string) session()->get('user_id'),
        ]);
    }

    // PUT admin/users/{id}
    public function update(string $id)
    {
        $this->findOr404($id);
        $isSelf = $id === (string) session()->get('user_id');

        if (! $this->validate($this->rules($id))) {
            return redirect()->back()->withInput()->with('errors', $this->validator->getErrors());
        }

        $data = [
            'name'     => trim((string) $this->request->getPost('name')),
            'username' => trim((string) $this->request->getPost('username')),
        ];

        // Admins cannot demote or deactivate themselves (prevents locking everyone out)
        if (! $isSelf) {
            $data['role']      = $this->request->getPost('role');
            $data['is_active'] = $this->request->getPost('is_active') ? 1 : 0;
        }

        $password = (string) $this->request->getPost('password');
        if ($password !== '') {
            $data['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        }

        $this->model->update($id, $data);

        return redirect()->to(site_url('admin/users'))->with('success', 'User updated.');
    }

    // DELETE admin/users/{id}
    public function delete(string $id)
    {
        $user = $this->findOr404($id);

        if ($id === (string) session()->get('user_id')) {
            return redirect()->to(site_url('admin/users'))->with('error', 'You cannot delete your own account.');
        }

        $this->model->delete($id);

        return redirect()->to(site_url('admin/users'))->with('success', 'User "' . $user['username'] . '" deleted.');
    }

    private function findOr404(string $id): array
    {
        return $this->model->find($id) ?? throw PageNotFoundException::forPageNotFound();
    }

    /**
     * Validation rules. On update, $id excludes the current record from the unique check
     * and the password becomes optional.
     */
    private function rules(?string $id = null): array
    {
        $unique = $id === null ? 'is_unique[users.username]' : "is_unique[users.username,id,{$id}]";

        return [
            'name'     => ['label' => 'Full name', 'rules' => 'required|max_length[100]'],
            'username' => [
                'label'  => 'Username',
                'rules'  => "required|min_length[3]|max_length[50]|alpha_dash|{$unique}",
                'errors' => ['is_unique' => 'That username is already taken.'],
            ],
            'role'     => ['label' => 'Role', 'rules' => 'required|in_list[' . implode(',', array_keys(UserModel::ROLES)) . ']'],
            'password' => ['label' => 'Password', 'rules' => ($id === null ? 'required' : 'permit_empty') . '|min_length[6]|max_length[72]'],
            'password_confirm' => [
                'label'  => 'Confirm password',
                'rules'  => 'matches[password]',
                'errors' => ['matches' => 'Passwords do not match.'],
            ],
        ];
    }
}
