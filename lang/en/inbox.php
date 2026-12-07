<?php

return [
    'branding' => '⚡ Sent with Blexchat',
    // The question on TikTok's card that carries the "Follow us first" button (40 characters at most).
    'follow_card_question' => 'Followed? Tap the button 👇',
    // Sent with the button again when TikTok says they do not follow yet (40 characters at most, to fit the card).
    'follow_not_yet' => 'Not following yet. Follow, then tap 👇',
    // Why an automation handed a conversation over to the owner ("Handed over to you").
    'handover' => [
        'unmatched' => 'Asked something the automation doesn’t answer.',
        'ai_unsure' => 'Blexchat AI wasn’t sure how to answer.',
        'ai_limit' => 'Blexchat AI reached this month’s reply limit.',
    ],

    // Setting a reminder on Free (the Reminders folder is a paid feature).
    'reminders_plan' => 'Reminders need a paid plan. Upgrade to set one.',

    // The email sent when a reminder is due.
    'reminder_due' => [
        'subject' => 'Reminder: your conversation with :name',
        'line' => 'You asked to be reminded about your conversation with :name. It is waiting for you in the inbox.',
        'button' => 'Open the inbox',
    ],
];
