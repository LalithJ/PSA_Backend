<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Connection;
use App\Models\Person;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ConnectionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = $request->get('status', 'accepted');
        
        $connections = Connection::with('person')
            ->where('user_id', $request->user()->id)
            ->where('status', $status)
            ->get()
            ->map(function($connection) {
                return [
                    'id' => $connection->id,
                    'person' => [
                        'id' => $connection->person->id,
                        'firstName' => $connection->person->first_name,
                        'lastName' => $connection->person->last_name,
                        'company' => $connection->person->company,
                        'position' => $connection->person->position,
                        'location' => $connection->person->location,
                        'avatar' => $connection->person->avatar_url,
                    ],
                    'status' => $connection->status,
                    'createdAt' => $connection->created_at,
                ];
            });

        return response()->json($connections->values());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'person_id' => 'required|string|uuid|exists:people,id'
        ]);

        // Check if connection already exists
        $existing = Connection::where('user_id', $request->user()->id)
            ->where('person_id', $data['person_id'])
            ->first();

        if ($existing) {
            return response()->json(['error' => 'Connection already exists'], 409);
        }

        $connection = Connection::create([
            'id' => Str::uuid(),
            'user_id' => $request->user()->id,
            'person_id' => $data['person_id'],
            'status' => 'pending'
        ]);

        return response()->json([
            'id' => $connection->id,
            'person_id' => $connection->person_id,
            'status' => $connection->status,
            'createdAt' => $connection->created_at,
        ], 201);
    }

    public function accept(string $id): JsonResponse
    {
        $connection = Connection::where('user_id', auth()->id())->find($id);

        if (!$connection) {
            return response()->json(['error' => 'Connection not found'], 404);
        }

        $connection->update(['status' => 'accepted']);

        return response()->json([
            'id' => $connection->id,
            'status' => $connection->status,
            'updatedAt' => $connection->updated_at,
        ]);
    }

    public function destroy(string $id): JsonResponse
    {
        $connection = Connection::where('user_id', auth()->id())->find($id);

        if (!$connection) {
            return response()->json(['error' => 'Connection not found'], 404);
        }

        $connection->delete();

        return response()->json(['message' => 'Connection removed successfully']);
    }
}