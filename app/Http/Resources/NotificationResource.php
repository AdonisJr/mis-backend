<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class NotificationResource extends JsonResource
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
            'title' => $this->data['title'],
            'body' => $this->data['body'],
            'data' => [
                'notification_id' => $this->id,
                'student_id' => $this->data['student_id'],
                'date' => $this->data['date'],
                'scan_id' => $this->data['scan_id'],
            ],
            'read_at' => $this->read_at,
            'created_at' => $this->created_at,
        ];
    }
}
