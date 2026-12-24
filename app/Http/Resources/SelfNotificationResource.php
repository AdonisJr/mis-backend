<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SelfNotificationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->data['kind'],
            'title' => $this->data['title'],
            'body' => $this->data['body'],
            'subject_id' => $this->data['subject_id'],
            'status' => $this->data['status'],
            'read_at' => $this->read_at,
            'created_at' => $this->created_at,
        ];
    }
}
