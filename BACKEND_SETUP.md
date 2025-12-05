# Laravel Backend Setup Guide

## Quick Start

1. Create Laravel Project:
   ```bash
   composer create-project laravel/laravel people-search-backend
   cd people-search-backend
   ```

2. Install Sanctum:
   ```bash
   composer require laravel/sanctum
   php artisan vendor:publish --provider="Laravel\\Sanctum\\SanctumServiceProvider"
   ```

3. Configure Database (.env):
   ```env
   DB_CONNECTION=pgsql
   DB_HOST=127.0.0.1
   DB_PORT=5432
   DB_DATABASE=people_search
   DB_USERNAME=your_username
   DB_PASSWORD=your_password
   ```

4. Run Setup:
   ```bash
   php artisan migrate
   php artisan serve
   ```

## Test API

Register user:
```bash
curl -X POST http://localhost:8000/api/register \\
  -H "Content-Type: application/json" \\
  -d '{"email":"test@example.com","password":"password","first_name":"John","last_name":"Doe"}'
```

Search people:
```bash
curl -X POST http://localhost:8000/api/people/search \\
  -H "Authorization: Bearer YOUR_TOKEN" \\
  -H "Content-Type: application/json" \\
  -d '{"query":"software","company":"Google"}'
```