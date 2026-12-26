<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

class Post extends Model
{
    use HasFactory;

    public const EVENT_TIMEZONE = 'Asia/Makassar';

    protected $fillable = [
        'category_id',
        'type',
        'title',
        'slug',
        'excerpt',
        'content',
        'image',
        'author',
        'read_time',
        'event_date',
        'event_time',
        'event_end_time',
        'event_link',
        'badge_label',
        'status',
        'published_at',
    ];

    protected $appends = [
        'image_url',
        'formatted_date',
        'event_status',
        'formatted_event_date',
        'formatted_event_time',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(PostCategory::class, 'category_id');
    }

    public function getEventStartCarbon(): ?Carbon
    {
        if ($this->type !== 'webinar' || empty($this->event_date) || empty($this->event_time)) {
            return null;
        }

        $dateStr = trim((string) $this->event_date);
        $timeStr = substr(trim((string) $this->event_time), 0, 5);

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr) || !preg_match('/^\d{2}:\d{2}$/', $timeStr)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d H:i', "{$dateStr} {$timeStr}", self::EVENT_TIMEZONE);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function getEventEndCarbon(): ?Carbon
    {
        $start = $this->getEventStartCarbon();
        if (!$start) {
            return null;
        }

        $endStr = substr(trim((string) $this->event_end_time), 0, 5);
        if ($endStr !== '' && preg_match('/^\d{2}:\d{2}$/', $endStr)) {
            try {
                $end = Carbon::createFromFormat('Y-m-d H:i', "{$this->event_date} {$endStr}", self::EVENT_TIMEZONE);
                if ($end->gt($start)) {
                    return $end;
                }
            } catch (\Throwable $e) {
            }
        }

        return $start->copy()->addHours(2);
    }

    public function getEventStatusValue(?Carbon $now = null): ?string
    {
        if ($this->type !== 'webinar') {
            return null;
        }

        $start = $this->getEventStartCarbon();
        $end = $this->getEventEndCarbon();
        if (!$start || !$end) {
            return 'ended';
        }

        $current = $now ?: Carbon::now(self::EVENT_TIMEZONE);

        if ($current->lt($start)) {
            return 'upcoming';
        }

        if ($current->lte($end)) {
            return 'ongoing';
        }

        return 'ended';
    }

    public static function filterActiveWebinars(Collection $posts): Collection
    {
        $now = Carbon::now(self::EVENT_TIMEZONE);

        return $posts
            ->filter(function (self $post) use ($now) {
                if ($post->type !== 'webinar') {
                    return true;
                }
                return in_array($post->getEventStatusValue($now), ['ongoing', 'upcoming'], true);
            })
            ->values();
    }

    public static function getUpcomingWebinars(int $limit = 5): Collection
    {
        $now = Carbon::now(self::EVENT_TIMEZONE);

        return static::with('category')
            ->where('type', 'webinar')
            ->get()
            ->filter(fn (self $post) => in_array($post->getEventStatusValue($now), ['ongoing', 'upcoming'], true))
            ->sortBy(function (self $post) use ($now) {
                $statusRank = $post->getEventStatusValue($now) === 'ongoing' ? 0 : 1;
                $startTs = $post->getEventStartCarbon()?->timestamp ?? PHP_INT_MAX;
                return sprintf('%d-%012d', $statusRank, $startTs);
            })
            ->take($limit)
            ->values();
    }

    protected function eventStatus(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->getEventStatusValue()
        );
    }

    protected function formattedEventDate(): Attribute
    {
        return Attribute::make(
            get: function () {
                if (empty($this->event_date)) {
                    return null;
                }

                $dateStr = trim((string) $this->event_date);
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
                    return $dateStr;
                }

                $days = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];
                $months = [
                    1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
                    'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
                ];

                try {
                    $d = Carbon::createFromFormat('Y-m-d', $dateStr, self::EVENT_TIMEZONE);
                    return ($days[$d->dayOfWeek] ?? '') . ', ' . $d->day . ' ' . ($months[$d->month] ?? $d->format('M')) . ' ' . $d->year;
                } catch (\Throwable $e) {
                    return $dateStr;
                }
            }
        );
    }

    protected function formattedEventTime(): Attribute
    {
        return Attribute::make(
            get: function () {
                if (empty($this->event_time)) {
                    return null;
                }

                $startStr = substr(trim((string) $this->event_time), 0, 5);
                if (!preg_match('/^\d{2}:\d{2}$/', $startStr)) {
                    return trim((string) $this->event_time);
                }

                $endStr = substr(trim((string) $this->event_end_time), 0, 5);
                if ($endStr !== '' && preg_match('/^\d{2}:\d{2}$/', $endStr)) {
                    return "{$startStr} - {$endStr} WITA";
                }

                return "{$startStr} WITA";
            }
        );
    }

    protected function imageUrl(): Attribute
    {
        return Attribute::make(
            get: function () {
                if (empty($this->image)) {
                    return null;
                }
                if (str_starts_with($this->image, 'http://') || str_starts_with($this->image, 'https://') || str_starts_with($this->image, '/')) {
                    return $this->image;
                }
                return '/storage/' . ltrim($this->image, '/');
            }
        );
    }

    protected function formattedDate(): Attribute
    {
        return Attribute::make(
            get: function () {
                $target = $this->published_at ?: $this->created_at;
                if (!$target) {
                    return '';
                }
                $months = [
                    1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
                    'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
                ];
                $d = Carbon::parse($target);
                return $d->day . ' ' . ($months[$d->month] ?? $d->format('M')) . ' ' . $d->year;
            }
        );
    }
}
