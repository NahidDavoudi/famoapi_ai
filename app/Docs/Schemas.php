<?php

declare(strict_types=1);

namespace App\Docs;

use OpenApi\Attributes as OA;

// Shared component schemas.
//
// `SuccessResponse` / `ErrorResponse` / `Pagination` describe the response
// envelope used by every endpoint. The remaining schemas model the domain
// entities that appear inside `data`.
//
// Controllers reference them with `ref: '#/components/schemas/<Name>'`.
#[OA\Schema(
    schema: 'ErrorResponse',
    type: 'object',
    description: 'Standard error envelope.',
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: false),
        new OA\Property(property: 'data', type: ['object', 'null']),
        new OA\Property(property: 'pagination', type: ['object', 'null']),
        new OA\Property(
            property: 'error',
            properties: [
                new OA\Property(property: 'code', type: 'string', example: 'VALIDATION_ERROR'),
                new OA\Property(property: 'message', type: 'string', example: 'Validation failed'),
            ],
            type: 'object'
        ),
    ],
    required: ['success', 'error']
)]
#[OA\Schema(
    schema: 'SuccessResponse',
    type: 'object',
    description: 'Standard success envelope. `data` holds the endpoint payload.',
    properties: [
        new OA\Property(property: 'success', type: 'boolean', example: true),
        new OA\Property(property: 'data', type: ['object', 'null']),
        new OA\Property(property: 'pagination', ref: '#/components/schemas/Pagination'),
        new OA\Property(property: 'error', type: ['object', 'null']),
    ],
    required: ['success']
)]
#[OA\Schema(
    schema: 'Pagination',
    type: 'object',
    properties: [
        new OA\Property(property: 'current_page', type: 'integer', example: 1),
        new OA\Property(property: 'per_page', type: 'integer', example: 20),
        new OA\Property(property: 'total', type: 'integer', example: 137),
        new OA\Property(property: 'total_pages', type: 'integer', example: 7),
    ]
)]
#[OA\Schema(
    schema: 'HealthResponse',
    type: 'object',
    properties: [
        new OA\Property(property: 'status', type: 'string', enum: ['healthy', 'degraded', 'unhealthy']),
        new OA\Property(property: 'database', properties: [
            new OA\Property(property: 'connected', type: 'boolean'),
            new OA\Property(property: 'latency_ms', type: 'number'),
        ], type: 'object'),
        new OA\Property(property: 'redis', properties: [
            new OA\Property(property: 'status', type: 'string'),
            new OA\Property(property: 'latency_ms', type: 'number'),
        ], type: 'object'),
        new OA\Property(property: 'version', type: 'string'),
        new OA\Property(property: 'time', type: 'string'),
    ]
)]
#[OA\Schema(
    schema: 'Course',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'title', type: 'string'),
        new OA\Property(property: 'description', type: ['string', 'null']),
        new OA\Property(property: 'price', type: ['number', 'null']),
        new OA\Property(property: 'is_published', type: 'boolean'),
        new OA\Property(property: 'display_order', type: 'integer'),
        new OA\Property(property: 'instructor_id', type: ['integer', 'null']),
        new OA\Property(property: 'created_at', type: ['string', 'null']),
        new OA\Property(property: 'updated_at', type: ['string', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'Student',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'full_name', type: 'string'),
        new OA\Property(property: 'phone', type: ['string', 'null']),
        new OA\Property(property: 'grade', type: ['string', 'null']),
        new OA\Property(property: 'major', type: ['string', 'null']),
        new OA\Property(property: 'supporter_id', type: ['string', 'null']),
        new OA\Property(property: 'is_active', type: 'boolean'),
        new OA\Property(property: 'created_at', type: ['string', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'Instructor',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'full_name', type: 'string'),
        new OA\Property(property: 'bio', type: ['string', 'null']),
        new OA\Property(property: 'avatar', type: ['string', 'null']),
        new OA\Property(property: 'is_active', type: 'boolean'),
    ]
)]
#[OA\Schema(
    schema: 'Supporter',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'full_name', type: 'string'),
        new OA\Property(property: 'phone', type: ['string', 'null']),
        new OA\Property(property: 'mobile_mask', type: ['string', 'null']),
        new OA\Property(property: 'is_active', type: 'boolean'),
    ]
)]
#[OA\Schema(
    schema: 'BlogPost',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'title', type: 'string'),
        new OA\Property(property: 'slug', type: 'string'),
        new OA\Property(property: 'excerpt', type: ['string', 'null']),
        new OA\Property(property: 'content', type: ['string', 'null']),
        new OA\Property(property: 'category', type: ['string', 'null']),
        new OA\Property(property: 'cover_image', type: ['string', 'null']),
        new OA\Property(property: 'views', type: 'integer'),
        new OA\Property(property: 'is_published', type: 'boolean'),
        new OA\Property(property: 'published_at', type: ['string', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'Testimonial',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'author_name', type: 'string'),
        new OA\Property(property: 'body', type: 'string'),
        new OA\Property(property: 'rating', type: ['integer', 'null']),
        new OA\Property(property: 'status', type: 'string', enum: ['pending', 'approved', 'rejected']),
        new OA\Property(property: 'is_featured', type: 'boolean'),
        new OA\Property(property: 'created_at', type: ['string', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'Admission',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'student_name', type: 'string'),
        new OA\Property(property: 'year', type: ['integer', 'null']),
        new OA\Property(property: 'exam_type', type: ['string', 'null']),
        new OA\Property(property: 'field', type: ['string', 'null']),
        new OA\Property(property: 'rank', type: ['integer', 'null']),
        new OA\Property(property: 'is_published', type: 'boolean'),
        new OA\Property(property: 'is_featured', type: 'boolean'),
    ]
)]
#[OA\Schema(
    schema: 'Appointment',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'student_id', type: 'integer'),
        new OA\Property(property: 'appointment_date', type: 'string'),
        new OA\Property(property: 'appointment_time', type: ['string', 'null']),
        new OA\Property(property: 'status', type: 'string', enum: ['pending', 'confirmed', 'completed', 'cancelled', 'absent', 'scheduled']),
        new OA\Property(property: 'note', type: ['string', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'Subscription',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'student_id', type: 'integer'),
        new OA\Property(property: 'course_id', type: 'integer'),
        new OA\Property(property: 'status', type: 'string', enum: ['pending', 'active', 'expired', 'cancelled', 'rejected']),
        new OA\Property(property: 'started_at', type: ['string', 'null']),
        new OA\Property(property: 'expires_at', type: ['string', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'File',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'mime_type', type: 'string'),
        new OA\Property(property: 'size', type: 'integer'),
        new OA\Property(property: 'url', type: 'string'),
        new OA\Property(property: 'created_at', type: ['string', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'Topic',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'parent_id', type: ['integer', 'null']),
        new OA\Property(property: 'title', type: 'string'),
        new OA\Property(property: 'level', type: ['integer', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'Plan',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'student_id', type: ['integer', 'null']),
        new OA\Property(property: 'week_start', type: ['string', 'null']),
        new OA\Property(property: 'payload', type: ['object', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'Thread',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'student_id', type: 'integer'),
        new OA\Property(property: 'supporter_id', type: ['integer', 'null']),
        new OA\Property(property: 'unread_count', type: 'integer'),
        new OA\Property(property: 'last_message_at', type: ['string', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'Message',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'thread_id', type: 'integer'),
        new OA\Property(property: 'sender_role', type: 'string', enum: ['student', 'supporter', 'admin']),
        new OA\Property(property: 'body', type: 'string'),
        new OA\Property(property: 'attachments', type: 'array', items: new OA\Items(ref: '#/components/schemas/File')),
        new OA\Property(property: 'created_at', type: ['string', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'Broadcast',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'supporter_id', type: 'integer'),
        new OA\Property(property: 'body', type: 'string'),
        new OA\Property(property: 'status', type: 'string'),
        new OA\Property(property: 'recipient_count', type: 'integer'),
        new OA\Property(property: 'created_at', type: ['string', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'TuitionTerm',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'student_id', type: 'integer'),
        new OA\Property(property: 'title', type: 'string'),
        new OA\Property(property: 'amount', type: 'number'),
        new OA\Property(property: 'paid_amount', type: 'number'),
        new OA\Property(property: 'due_date', type: ['string', 'null']),
        new OA\Property(property: 'status', type: 'string'),
    ]
)]
#[OA\Schema(
    schema: 'TutoringClassroom',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'instructor_id', type: 'integer'),
        new OA\Property(property: 'title', type: 'string'),
        new OA\Property(property: 'subject', type: ['string', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'DailySession',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'session_date', type: 'string'),
        new OA\Property(property: 'status', type: 'string'),
        new OA\Property(property: 'student_count', type: 'integer'),
    ]
)]
#[OA\Schema(
    schema: 'Referral',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'student_id', type: 'integer'),
        new OA\Property(property: 'status', type: 'string', enum: ['pending', 'started', 'done', 'cancelled']),
        new OA\Property(property: 'started_at', type: ['string', 'null']),
        new OA\Property(property: 'ended_at', type: ['string', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'SessionTemplate',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'weekday', type: 'integer'),
        new OA\Property(property: 'title', type: 'string'),
        new OA\Property(property: 'start_time', type: ['string', 'null']),
        new OA\Property(property: 'end_time', type: ['string', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'InternalManager',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'username', type: 'string'),
        new OA\Property(property: 'full_name', type: 'string'),
        new OA\Property(property: 'is_active', type: 'boolean'),
    ]
)]
#[OA\Schema(
    schema: 'ActivityLog',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'user_id', type: ['integer', 'null']),
        new OA\Property(property: 'action', type: 'string'),
        new OA\Property(property: 'created_at', type: ['string', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'CurriculumNode',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'parent_id', type: ['integer', 'null']),
        new OA\Property(property: 'title', type: 'string'),
        new OA\Property(property: 'level', type: ['integer', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'ExamSession',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'integer'),
        new OA\Property(property: 'title', type: 'string'),
        new OA\Property(property: 'exam_date', type: ['string', 'null']),
        new OA\Property(property: 'status', type: 'string'),
    ]
)]
#[OA\Schema(
    schema: 'AnswerSheet',
    type: 'object',
    properties: [
        new OA\Property(property: 'session_id', type: 'integer'),
        new OA\Property(property: 'units', type: 'array', items: new OA\Items(type: 'object')),
    ]
)]
#[OA\Schema(
    schema: 'LernitoShelf',
    type: 'object',
    properties: [
        new OA\Property(property: 'id', type: 'string'),
        new OA\Property(property: 'name', type: 'string'),
        new OA\Property(property: 'question_count', type: 'integer'),
        new OA\Property(property: 'synced_at', type: ['string', 'null']),
    ]
)]
#[OA\Schema(
    schema: 'SmsPatternItem',
    type: 'object',
    properties: [
        new OA\Property(property: 'db_body_id', type: ['integer', 'null']),
        new OA\Property(property: 'env_body_id', type: ['integer', 'null']),
        new OA\Property(property: 'source', type: 'string', enum: ['database', 'env', 'unset']),
        new OA\Property(property: 'is_configured', type: 'boolean'),
        new OA\Property(property: 'pattern_text', type: 'string'),
    ]
)]
final class Schemas
{
}
