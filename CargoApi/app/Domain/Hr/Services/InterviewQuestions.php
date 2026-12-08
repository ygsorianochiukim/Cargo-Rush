<?php

declare(strict_types=1);

namespace App\Domain\Hr\Services;

class InterviewQuestions
{
    public static function forPosition(string $title, bool $drives, bool $adaptive): array
    {
        [$competency, $scenarios] = match (true) {
            preg_match('/\bdispatch(?:er)?\b/i', $title) === 1 => ['Dispatch judgment', [
                'A truck breaks down with two deliveries still due this afternoon. How would you decide what to handle first?',
                'A customer needs a new delivery time, and you have conflicting updates about where the truck is. What would you tell the customer?',
            ]],
            preg_match('/\b(?:warehouse|helper)\b/i', $title) === 1 => ['Handling and safety', [
                'You spot a mismatch between the shipment labels and the paperwork just before the truck is sealed. What would you do?',
                'A teammate asks you to help move a load that looks unstable while everyone is rushing. How would you handle it?',
            ]],
            $drives || preg_match('/\bdriver\b/i', $title) === 1 => ['Safety judgment', [
                'During a pre-trip check, you find a defect that could make the truck unsafe. Dispatch says the delivery is urgent. What would you do first?',
                'You are on the road and conditions get worse as you approach a tight delivery deadline. How would you decide whether to continue?',
            ]],
            default => ['Work judgment', [
                'You notice important information is missing just before a task is due. How would you handle that?',
                'Two people give you different instructions for the same urgent task. How would you decide what to do next?',
            ]],
        };

        $topics = [
            $competency => $scenarios,
            'Team communication' => [
                'Can you tell me about a time you and a teammate disagreed on how to get something done and how you handled it?',
                'Think of a time a teammate misunderstood what needed to happen. How did you clear it up?',
            ],
            'Reliability and handover' => [
                'Say it is almost the end of your shift and you cannot finish an important assignment. How would you hand it over?',
                'Imagine the next shift has to pick up a task you started. What would you tell them before you leave?',
            ],
        ];

        $openers = [
            'Thanks for applying. Can you tell me about something you have done that would help you in this role? An example from work, school, training, or volunteering is welcome.',
            'Hi, thanks for making time today. What is one experience that prepared you for this role? It can be from work, school, training, or volunteering.',
        ];
        $questions = [['competency' => 'Relevant experience', 'prompt' => $openers[array_rand($openers)]]];
        $order = array_keys($topics);
        shuffle($order);
        foreach ($order as $topic) {
            $questions[] = [
                'competency' => $topic,
                'prompt' => $topics[$topic][array_rand($topics[$topic])],
                'adaptive' => $adaptive,
            ];
        }

        if ($adaptive) {
            $questions[] = ['competency' => 'Follow-up', 'adaptive' => true,
                'prompt' => 'Before we wrap up, choose one example from earlier. How did you know your approach worked?'];
        }

        return $questions;
    }
}
