**Breaking for JMAP clients: calendars are served under the IETF URN only.** The JMAP server no
longer advertises `urn:plmail:params:jmap:calendars`. `Calendar/get` and `CalendarEvent/*` answer
under `urn:ietf:params:jmap:calendars`, always in the draft's shape (`calendarIds`, one
`recurrenceRule`, `baseEventId`). The Android app already reads it; the iOS app follows later.
