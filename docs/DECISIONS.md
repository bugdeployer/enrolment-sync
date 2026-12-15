# Engineering Decisions

**Q: 1. Should existing enrolments missing from the source file be deleted, suspended or retained?**

**D:** Retain existing enrolments that are not present in the incoming CSV. Treat the CSV as the source of truth for the records it contains rather than the entire database.

**E:** The brief states that the database must match the source CSV after an import. My initial interpretation was that records missing from the file should be removed from the database. However, the requirements do not explicitly state whether each CSV represents a complete snapshot or an incremental export.

I considered a scenario where an institution exports its enrolments in batches. If the first batch is imported today and the second batch is imported tomorrow, deleting records that are absent from the second batch would result in the loss of previously imported enrolments.

I considered three approaches:

- Deleting missing enrolments would satisfy a literal interpretation of the source-of-truth requirement, but could result in unintended data loss.
- Suspending missing enrolments would be less destructive, but would still alter valid records based on an assumption rather than explicit source data.
- Retaining missing enrolments would support incremental imports without modifying records outside the scope of the incoming file.

I also considered conditional reconciliation, where deletion would only be permitted when certain conditions are satisfied. However, this would introduce additional business rules, implementation complexity and testing requirements without addressing the underlying problem of not knowing whether the file is complete.

As more edge cases are discovered, maintaining these conditions could become increasingly difficult. I do not think introducing this complexity is justified when deletion itself has not been explicitly required.

Another observation is that the specified diff actions are create, update, unchanged, skip and conflict. There is no delete action. This supports, but does not prove, a non-destructive interpretation because the classifications describe incoming rows rather than absent records. The source also provides an explicit suspended status, meaning that suspension can already be communicated through incoming records.

For these reasons, I consider non-destructive, record-level synchronization to be the more appropriate approach under the current requirements. Existing records should only be modified when the source explicitly provides eligible data for them.

The limitation of this decision is that it does not satisfy a strict full-snapshot interpretation of the source-of-truth requirement. If that is the intended behaviour, the deletion policy and synchronization scope would need further clarification.

---

**Q: 2. How do we determine whether a file represents a complete snapshot?**

**D:** Do not attempt to determine snapshot completeness from the contents of the CSV. Treat incoming files as potentially incremental exports unless the business provides an explicit completeness guarantee.

**E:** After examining the required CSV fields, I found that the information provided describes individual enrolments rather than the export itself.

There is no field identifying the scope of the export, the expected number of records, the batch identifier or whether the file contains the complete enrolment dataset.

The source_updated_at field cannot reliably be used for this purpose because it represents when an individual source record was last updated, not when the complete dataset was exported.

I considered whether a file could be treated as complete if all its records passed validation. However, data validity and dataset completeness are two different things. A CSV containing 100 valid enrolments could still represent only a small portion of an institution's enrolments.

Similarly, comparing the number of incoming records against the number of existing database records would not provide a reliable answer. A smaller export could represent an incremental batch, a course-specific export or a legitimate reduction in enrolments.

Attempting to infer completeness using these conditions would introduce unreliable assumptions into a data synchronization process. It could also create unnecessary processing and maintenance overhead without providing a meaningful guarantee of correctness.

I believe the responsibility for establishing whether an export is complete should belong to the source system or the business process producing the export. The importer should not attempt to infer information that is not present in its input.

If full snapshot synchronization is introduced in the future, I would expect the source to provide an explicit synchronization scope, snapshot generation timestamp and a reliable indication of completeness.

Until then, the application will not make destructive changes based on the absence of records from an incoming file.

---

**Q: 3. How do we prevent an older snapshot from removing newer enrolments?**

**D:** Retain existing enrolments that are absent from the incoming CSV and use source_updated_at to determine whether an incoming record is eligible to update an existing record.

An incoming record must not overwrite a stored record with a newer source timestamp.

**E:** The order in which files are imported does not necessarily reflect the order in which the source data was generated or updated. An administrator could accidentally import an older export after a more recent one.

For example, an enrolment created on December 15 would not appear in an export generated on December 10. If the older export were imported afterward and treated as a complete snapshot, the newer enrolment could be removed despite being valid.

I considered using the latest source_updated_at value in the CSV as an indicator of the freshness of the entire file. However, this would not be reliable because the timestamp represents an individual record's last update rather than the generation time of the export.

I also considered recording when each file was imported, but the import timestamp only tells us when the application received the data, not how recent or complete the source data is.

Neither approach provides sufficient information to determine whether a missing enrolment was intentionally removed or simply did not exist when the export was generated.

Our decision to use non-destructive synchronization eliminates this particular deletion risk without requiring additional snapshot tracking or reconciliation logic.

For records that are present in both the CSV and the database, source_updated_at provides a basis for determining which version takes precedence.

This protection should be enforced during persistence as well as during diff calculation. Relying solely on the preview could allow older information to overwrite newer information if another import modifies the database between preview and apply.

I believe this approach is appropriate because it uses the information actually available in the source data rather than introducing unreliable assumptions about the freshness of an entire file.

I also considered using the file's creation or modification timestamp to determine whether an export is newer than a previous import. However, filesystem timestamps describe the file itself rather than the freshness of the records it contains. Copying, downloading or modifying a file could change these timestamps without changing the underlying source data.

Even if the file timestamp accurately represented when the export was generated, it would not establish whether the export was complete or whether an absent enrolment was intentionally removed.

Therefore, I decided not to use file metadata as a basis for synchronization decisions. Record-level freshness will be determined using source_updated_at, which is the timestamp explicitly provided by the source for that purpose.

---

**Q: 4. Should an empty file be allowed to remove existing enrolments?**

**D:** No. A CSV containing the required headers but no data records should be treated as a valid import with no changes. A completely empty file or a file without the required headers should be rejected as structurally invalid.

Under no circumstances should an empty import remove or suspend existing enrolments.

**E:** An empty CSV could be the result of several situations. The source system might have no new enrolments to export, an administrator might have selected an incorrect filter, or the export process might have failed.

Without additional information from the source system, we cannot distinguish between these situations.

I considered rejecting all files containing no enrolment records. While this would prevent accidental destructive operations, it would also reject potentially legitimate exports where there are simply no new or updated enrolments.

Since we have decided to support incremental imports, an export containing valid headers and no records is a reasonable input. It should produce an empty preview and leave the database unchanged.

For JSON output, a successful dry run of such a file should return:

    {"rows":[]}

A completely empty file is different because it does not contain the headers needed to establish whether it follows the expected CSV structure. Such a file should be rejected with a clear error rather than treated as a successful import.

This distinction allows us to handle legitimate empty datasets without silently accepting malformed files.

I do not think a separate deletion safeguard or additional confirmation mechanism is necessary because our synchronization policy does not remove records based on their absence from the source file.

This keeps the behaviour consistent with our previous decisions while avoiding unnecessary implementation complexity.

---

**Q: 5. What happens to existing enrolments whose incoming records are invalid or conflicting?**

**D:** Preserve the existing enrolment and exclude invalid or conflicting incoming records from persistence. These records should also not be allowed to modify associated personal information.

Report the affected records and their reasons so the user can correct the source data and retry the import.

**E:** The purpose of validation is to prevent incorrect information from entering the system. If an incoming record fails validation, we cannot consider it a reliable representation of the intended enrolment state.

For example, if an existing enrolment has a valid date range but an incoming record contains an end date earlier than its start date, replacing the existing information would compromise data integrity.

The same applies to role conflicts. If two incoming records assign different roles to the same person within the same course, we cannot determine which role is correct based solely on the information provided. Selecting either record would mean making a business decision without sufficient evidence.

I considered three approaches:

- Reject the entire import whenever an invalid or conflicting record is found.
- Apply the valid portions of an invalid record while ignoring its problematic fields.
- Reject the affected records entirely while allowing other eligible records to be imported.

Rejecting the entire import would be unnecessarily restrictive, especially considering that real files may contain hundreds of thousands of records and are expected to contain inconsistencies.

Applying individual valid fields from an otherwise invalid record would introduce partial updates. This could produce a combination of old and new information that never actually existed in the source system. It would also introduce additional complexity when determining which fields can safely be updated.

I decided to reject affected records as a whole while allowing unrelated valid records to proceed. This maintains record-level consistency without preventing the entire dataset from being processed.

This protection should extend to associated person information. An invalid or conflicting enrolment should not be used as the basis for updating a person's name, although another independently eligible record belonging to the same person may still provide a valid update.

I believe this approach is consistent with the purpose of validation and our previous decision to avoid destructive synchronization. Existing valid information should take precedence over incoming information that cannot be reliably interpreted.

---

**Q: 6. Is an enrolment uniquely identified by email and course, or email, course and role?**

**D:** An enrolment is uniquely identified by the person and course. The role is a mutable attribute of the enrolment rather than part of its identity.

Enforce this uniqueness at the database level. A person should be identified by their normalised email address.

**E:** The brief defines duplicates as records containing the same email, course and role. However, it also defines records sharing the same email and course but containing different roles as conflicts.

I considered using all three fields as the unique identifier because this would directly reflect the duplicate detection rule. However, doing so would allow multiple enrolments with different roles to coexist for the same person within the same course.

For example, a person could initially be imported as a student and subsequently as a teacher. If the role were part of the unique identifier, the second import could create another enrolment instead of updating the existing one.

While the database would consider both records valid and unique, this would be inconsistent with my interpretation of the role conflict requirement, which suggests that a person should have one role per course.

I therefore decided to distinguish between the identity of an enrolment and the attributes describing it. The person's identity and course determine which enrolment is being referenced, while the role describes their current relationship with that course.

This also allows legitimate role changes to be represented as updates without creating additional enrolments.

However, using person and course as a unique constraint introduces a consideration during conflict detection. If incoming records were inserted directly into the permanent table, the uniqueness constraint or an upsert operation could prevent us from preserving both conflicting records for analysis.

For this reason, incoming records should first be processed in a separate staging area that preserves their individual row numbers and values without enforcing the permanent enrolment uniqueness constraint.

This allows us to distinguish between duplicates and role conflicts before making any changes to persistent data.

The permanent database should enforce one enrolment per person and course through a composite unique constraint. Application-level validation remains responsible for identifying and reporting conflicts, while the database constraint provides an additional guarantee against inconsistent persisted data.

I believe data integrity should not depend entirely on the correctness of application code. Even a correctly implemented function can produce incorrect business outcomes if the underlying data is inconsistent.

The assumption here is that a person can only hold one role per course at a given time. Although the brief does not explicitly establish this restriction across separate imports, it is consistent with the specified within-file role conflict behaviour. If multiple simultaneous roles are intended to be supported in the future, both the identity constraint and conflict detection rules would need to be reconsidered.

---

**Q: 7. How should a role change between separate imports be handled?**

**D:** Treat a role change as an update to the existing enrolment, subject to validation and stale data protection.

**E:** The brief explicitly defines role conflicts as records within the same file that share an email and course but have different roles. It does not prohibit role changes between separate imports.

Since we have established that an enrolment is identified by the person and course, the role is simply an attribute that can be updated alongside the other enrolment attributes.

There is no reason to introduce a separate role transition mechanism or create another enrolment when the role changes. The existing update and stale data protection rules are sufficient.

Cases where timestamps are equal but the incoming values differ will follow the separate decision regarding equal timestamps.

---

**Q: 8. What happens when the same email has different names across multiple courses?**

**D:** Separate person information from enrolment information. Each normalised email address should identify a single person whose record can be referenced by multiple enrolments.

Use the most recent eligible source information when updating personal attributes.

Handle personal information inconsistencies independently of enrolment classification. Differences in names alone should not cause otherwise valid enrolments across different courses to be rejected.

Resolve personal information in the following order, using the maximum source timestamp among eligible incoming records for each person:

1. If no eligible incoming record exists, leave the person unchanged.
2. If the stored person timestamp is newer than the maximum incoming timestamp, preserve the stored name and timestamp.
3. If the stored timestamp equals the maximum incoming timestamp, preserve the stored name and report any differing names at that timestamp as warnings.
4. If the person does not exist, or the maximum incoming timestamp is newer than the stored timestamp, use the first eligible occurrence at that maximum timestamp in CSV row order. Report conflicting names at that timestamp as warnings.

Whenever a newer person version is accepted, advance its source timestamp even if the normalised name remains identical.

**E:** I initially considered storing all information in a single enrolments table to simplify persistence, reduce database joins and make bulk imports more straightforward.

However, the brief explicitly establishes email as the identifier of a person. Storing personal information independently across multiple enrolments could therefore allow inconsistent information to coexist for the same individual.

For example, a person could appear as Joe Rosas in one course and Emerjoe Rosas in another despite having the same email address.

Both enrolments could be valid according to the specified validation, duplicate and role conflict rules. However, storing their names independently would introduce uncertainty about which name should be used when retrieving personal information.

It would also introduce update anomalies. A correction to a person's name in one enrolment would not necessarily be reflected in their other enrolments.

Although a denormalised table would simplify implementation, I do not think implementation convenience should take precedence over data integrity. Correct application logic cannot guarantee reliable results when the underlying data is inconsistent.

I therefore decided to separate personal information from enrolment information and enforce email uniqueness at the database level.

However, database normalisation alone does not establish which version of a person's name is correct. A separate policy is needed to determine which incoming information takes precedence.

I considered the following approaches:

- Using the first occurrence of a person's name, which is deterministic but could preserve outdated information.
- Using the last occurrence, which assumes that CSV ordering represents information freshness.
- Using the most recent source_updated_at value, which provides a basis for determining which source record is newer.
- Rejecting all records belonging to a person whenever inconsistent names are encountered.

I decided to use the most recent eligible source information. The person record should maintain its own source timestamp to prevent older personal information from overwriting newer information.

Only records that have passed validation, duplicate detection, role conflict detection and enrolment-level freshness checks, including equal-timestamp enrolment inconsistency checks, should contribute to personal information updates. Eligible records include creates, updates and otherwise unchanged enrolments; skipped and conflicting rows must not contribute.

Person-level and enrolment-level timestamp comparisons should be performed independently. For example, an incoming record may contain older personal information but represent a valid enrolment in a course that does not yet exist in the database.

In this situation, the new enrolment should be created while the newer stored personal information remains unchanged.

I also considered rejecting records containing conflicting names with identical timestamps. However, after reviewing the brief, I found that this would introduce an additional rejection rule that is not explicitly required.

The brief defines role conflicts using email, course and role. Differences in names across separate courses do not satisfy this definition. Rejecting these enrolments solely because of inconsistent names could therefore prevent otherwise valid enrolments from being imported.

If equally recent incoming records contain different names, the source does not provide sufficient information to determine which name is correct.

Where an existing person record has a newer or equal source timestamp, its name and timestamp should be preserved. Only when creating a person or accepting a strictly newer person version should the first eligible occurrence at the maximum incoming timestamp be used as a deterministic fallback. The accepted timestamp should advance even if the name itself is unchanged.

This fallback does not establish that the selected name is factually correct. The inconsistency should therefore be reported as a warning so that the source information can be investigated and corrected.

The warning should not alter the required CLI JSON structure or incorrectly classify an otherwise valid enrolment as a role conflict. If an otherwise unchanged enrolment contributes to a person update, its enrolment classification remains unchanged, but the associated person change must be visible in the detailed preview and result.

Person and enrolment changes should be calculated before persistence, included in the preview where applicable and applied within the same transaction to maintain consistency if persistence fails.

A limitation of this approach is that the source does not provide separate timestamps for personal and enrolment information. I am assuming that source_updated_at represents the freshness of the entire source record.

This assumption would need to be confirmed with the business.

I believe this approach balances data integrity with compliance with the specified import rules. It maintains a consistent representation of each person without introducing additional rejection conditions that could prevent legitimate enrolments from being synchronized.

---

**Q: 9. What level of name normalisation should be performed?**

**D:** Apply conservative name normalisation by removing surrounding whitespace, reducing consecutive whitespace to a single space and normalising equivalent Unicode representations.

Preserve the original capitalisation, punctuation, accents and other meaningful characters. Do not attempt to automatically correct names or infer their intended spelling.

**E:** The brief requires display names to be normalised before saving but does not specify the extent of normalisation.

I considered converting names to a standard title case to maintain consistent formatting across the database. However, personal names do not always follow conventional capitalisation rules.

For example, converting McDonald to title case could result in Mcdonald. Other names may contain prefixes, apostrophes, hyphens or capitalisation patterns that should be preserved.

The provided sample also contains the surname O'Brien, which demonstrates why punctuation should not be treated as unwanted input.

I considered removing special characters to simplify name validation and comparison. However, this would potentially alter legitimate names, particularly those containing accented characters or punctuation used in different languages and cultures.

I do not think the importer has sufficient information or authority to determine how a person's name should be spelled or capitalised.

Since email addresses are used to identify people rather than their names, there is also no need to aggressively normalise names for identity matching.

I decided to limit normalisation to formatting differences that do not materially alter the supplied information. Removing unnecessary whitespace and normalising equivalent Unicode representations should improve consistency without changing the intended name.

Unicode normalisation should preserve meaningful characters rather than converting names to ASCII or removing accents.

Name normalisation should occur before validation, comparison and persistence. For example, a name containing only whitespace should be considered missing after normalisation.

This also prevents unnecessary updates when incoming names differ from stored names only because of insignificant whitespace or equivalent character representations.

The limitation of this approach is that inconsistent capitalisation may remain in the stored data. However, I consider preserving potentially intentional capitalisation preferable to automatically modifying personal information without an explicit business requirement.

---

**Q: 10. What happens when incoming and stored timestamps are equal but their values differ?**

**D:** Evaluate person and enrolment attributes independently using their respective stored source timestamps.

For enrolments:

- If the incoming timestamp is older, skip the record.
- If the timestamps are equal and the normalised enrolment attributes are identical, classify the enrolment as unchanged.
- If the timestamps are equal but the enrolment attributes differ, preserve the existing enrolment and report the inconsistency.
- If the incoming timestamp is newer, update the enrolment, including its source timestamp, even if the remaining attributes are identical.

For personal information, follow the resolution policy established in Q8. Equal-timestamp name inconsistencies should be reported as warnings without preventing independently eligible enrolments from being imported.

The CLI classification and diagnostic mapping should follow Q13.

**E:** The requirements explicitly state that older incoming information must not overwrite newer stored information. However, they do not specify what should happen when timestamps are identical but the associated values differ.

For example, an existing enrolment and an incoming enrolment could have the same source_updated_at value while assigning different roles or statuses to the person.

In this situation, the timestamp does not provide sufficient information to establish which version is correct.

I considered allowing incoming records with equal timestamps to overwrite existing records. This would be straightforward to implement and could accommodate source systems that modify information without updating their timestamps.

However, it would effectively introduce a last-write-wins policy based on import order rather than source data freshness.

Consider two CSV files containing different information for the same enrolment but identical source timestamps. Importing these files alternately could repeatedly change the stored information despite neither version being established as newer.

The resulting database state would depend on which file happened to be imported last.

I also considered introducing a deterministic tie-breaking mechanism based on field values, file hashes or row order. While this could produce predictable results, none of these values provides evidence that one version of the business data is more accurate than another.

Deterministic behaviour alone does not guarantee data correctness.

I decided to preserve existing enrolment information when timestamps are equal but the incoming enrolment attributes differ. The inconsistency should be reported so that the source data can be investigated and corrected.

Following the decision established in Q13, these records should be classified as skip with stale_source as a compatibility mapping, while the internal diagnostic should accurately identify the equal-timestamp inconsistency.

However, this policy should not treat person and enrolment information as a single versioned entity.

Since we have separated personal information from enrolment information, each entity maintains its own source timestamp. Their attributes and freshness should therefore be evaluated independently.

For example, a person's stored name may have been updated through another course enrolment after their original enrolment was imported. Comparing the incoming name directly against the current person record as part of the enrolment comparison could incorrectly classify an otherwise unchanged enrolment as inconsistent.

Enrolment comparisons should therefore only consider attributes belonging to the enrolment, while personal information should be evaluated separately according to Q8.

Where an existing person record has an equally recent but different name, its current name should be preserved and the inconsistency reported as a warning.

Where multiple equally recent eligible records provide conflicting names, the first eligible occurrence at the maximum incoming timestamp should be used only when creating the person or accepting a strictly newer person version. Newer or equally recent stored personal information must be preserved, as specified in Q8.

This fallback is necessary to avoid rejecting otherwise valid enrolments because of an additional conflict rule that the brief does not establish. It does not imply that the selected name is factually correct.

Records rejected because of enrolment-level inconsistencies should not contribute to personal information updates, consistent with Q5.

Another consideration is how to handle incoming records that contain identical business attributes but have a newer source timestamp.

Although the business attributes have not changed, the stored source timestamp should still be updated.

For example, suppose an enrolment was last updated at 10:00. An incoming record contains identical attributes but has a source timestamp of 12:00. If the stored timestamp remains at 10:00, a subsequent record containing different attributes and a timestamp of 11:00 could incorrectly overwrite information that we have already established as current at 12:00.

The source timestamp is therefore part of the persisted state and must be advanced whenever a newer eligible version is accepted.

Timestamp comparisons should use converted UTC values rather than the original timestamp strings. Attribute comparisons should use normalised values so that insignificant formatting differences do not introduce unnecessary updates or inconsistencies.

The limitation of this approach is that legitimate corrections from source systems that do not update their timestamps would not be applied automatically. If such behaviour is expected, the business would need to establish an alternative versioning or conflict resolution policy.

I believe this approach supports idempotency, protects newer information and maintains consistency with the specified enrolment classification rules without introducing unnecessary rejection conditions.

---

**Q: 11. How should overlapping duplicate and role conflict rules be classified?**

**D:** Role conflict detection should take precedence over duplicate detection.

After validation, group records by normalised email and course code. If a group contains different roles, classify every valid record within that group as conflict with the reason role_conflict_in_file.

Duplicate detection should only be applied to valid records that are not involved in role conflicts.

For duplicates, the first valid occurrence takes precedence. Subsequent occurrences should be classified as stale_source if their source timestamp is older than the first occurrence, or duplicate_in_file otherwise.

**E:** The brief defines duplicates using email, course and role, while role conflicts are defined using email and course with different roles.

These rules can overlap. For example, consider three records belonging to the same person and course:

- Row 1: student
- Row 2: student
- Row 3: teacher

If duplicate detection is performed first and the second record is immediately excluded from further processing, only the first and third records might be classified as role conflicts.

However, the brief explicitly states that every valid record sharing the same email and course with different roles should be classified as a conflict. Therefore, all three records should receive the role_conflict_in_file classification.

I considered applying duplicate detection first because it could reduce the number of records requiring further processing. However, doing so would risk losing information needed to classify every affected row correctly.

A duplicate is redundant information, whereas a role conflict represents contradictory information about the intended enrolment state. Resolving redundancy before identifying contradictions could conceal the actual problem with the source data.

I also considered using source timestamps to resolve role conflicts by selecting the most recent role. However, this would contradict the explicit requirement to classify all affected records as conflicts.

I decided that classification should follow this order:

1. Normalise and validate incoming records.
2. Exclude invalid records from subsequent classification.
3. Detect role conflicts across all remaining records.
4. Detect duplicates among records not involved in role conflicts.
5. Compare eligible records against persistent database records.

Within duplicate groups, subsequent records should be compared against the first valid occurrence rather than the immediately preceding row. This is consistent with the requirement that the first occurrence wins.

The staging area will preserve individual records and their original row numbers, allowing these checks to be performed without losing information or prematurely modifying persistent data.

This also allows us to use set-based database operations rather than repeatedly scanning the complete dataset for each incoming record.

I believe this ordering is appropriate because it follows the explicit business rules while maintaining deterministic classification and avoiding unnecessary processing of records that are already ineligible for persistence.

---

**Q: 12. Which validation reason takes precedence when a record has multiple problems?**

**D:** Use the following validation precedence when assigning the primary reason for an invalid record:

1. Missing required field (missing_field).
2. Invalid email (invalid_email).
3. Unsupported role (missing_field compatibility mapping).
4. Unsupported status (missing_field compatibility mapping).
5. Invalid timestamp (bad_date).
6. End date earlier than start date (ends_before_start).

This is the precedence of actual validation failures, not the precedence of their mapped CLI reason codes. Unsupported role and status values are distinct internal diagnostics; their compatibility mapping is explained in Q13. Within a validation category, use the required column order for diagnostic ordering.

The CLI must return one primary reason per row, while the web interface and rejected record report should provide additional validation details where applicable.

Invalid records must not participate in duplicate detection, role conflict detection or persistence.

**E:** The brief specifies the available validation reason codes and requires validation to occur before duplicate and role conflict detection. However, it does not define which reason should take precedence when a record fails multiple validation checks.

For example, a record could contain an invalid email, a missing last name and an invalid timestamp.

All three are legitimate validation failures, but the required CLI JSON structure only permits one reason per row.

I considered returning whichever validation error is encountered first during implementation. However, this would make the application's externally observable behaviour dependent on the internal ordering of validation functions.

A future refactoring could unintentionally change the reported reason even though the underlying validation rules remained the same.

I also considered returning all validation errors directly through the CLI JSON response. Although this would provide more useful information to the user, it would violate the exact output contract specified in the brief.

I decided to establish an explicit validation precedence that is independent of implementation details.

Required field validation should come first because subsequent checks may depend on those fields being present. For example, an empty email should be reported as missing_field rather than invalid_email.

Email validation should follow because email establishes the identity of the person associated with the enrolment.

Role and status validation should follow email validation, with role checked before status. Unsupported non-empty values are distinct from missing fields even though they share a CLI compatibility reason under Q13.

Timestamp validation should occur before date range validation. We cannot reliably determine whether an enrolment ends before it starts if either timestamp is invalid.

Date range validation should therefore only be performed when both relevant timestamps have been successfully interpreted.

Where possible, other independent validation failures should still be collected and made available through the web interface and rejected record report. However, the CLI JSON response should contain only the primary reason according to the established precedence.

This distinction allows us to satisfy the machine-readable CLI contract while providing more useful feedback to users who need to correct their source data.

The limitation is that the chosen validation precedence is an interpretation rather than an explicitly specified requirement. If the business expects another ordering, the precedence should be adjusted centrally without changing the individual validation rules.

I believe defining this behaviour explicitly is preferable to allowing implementation order to determine the reported results accidentally. It also makes the classification rules easier to test and maintain.

---

**Q: 13. Which reason codes should be used for invalid roles and statuses?**

**D:** Reject unsupported roles and statuses during validation.

For the required CLI JSON output, classify these records as skip with the reason missing_field, treating an unsupported value as the absence of an acceptable value for a required field.

For equal-timestamp enrolment inconsistencies that prevent an update, use skip with the reason stale_source as a compatibility mapping.

Maintain accurate internal error details independently of the CLI reason codes. The web interface, rejected record report and CLI diagnostic output should provide the actual reasons where applicable.

Personal information inconsistencies should be reported as warnings and handled according to Q8 without changing the classification of otherwise eligible enrolments.

Do not extend the required CLI JSON structure or its permitted reason codes without business clarification.

**E:** The brief explicitly defines the supported roles as student, teacher and assistant, and the supported statuses as active and suspended.

Any unsupported value should fail validation. However, the brief only provides the following reason codes:

- ok
- invalid_email
- missing_field
- bad_date
- ends_before_start
- role_conflict_in_file
- stale_source
- duplicate_in_file

There are no dedicated reason codes for invalid roles, invalid statuses or equal-timestamp inconsistencies.

This creates a conflict between two requirements. The application must clearly report invalid values, but the specified CLI JSON contract does not provide sufficient reason codes to accurately describe every possible validation failure.

I considered introducing additional reason codes such as invalid_role and invalid_status. This would provide more accurate information but would extend an explicitly defined interface. Consumers expecting only the specified reason codes could fail to interpret the response correctly.

I also considered classifying unsupported roles as role conflicts. However, this would be inconsistent with the brief because a role conflict involves otherwise valid records assigning different roles to the same person within the same course.

An unsupported role is a validation failure and should be excluded before conflict detection takes place.

Of the available validation reason codes, missing_field is the closest applicable option if interpreted as a required field not containing an acceptable value.

I acknowledge that this mapping is not semantically accurate when a field is present but contains an unsupported value. It is a compatibility workaround rather than a redefinition of what constitutes a missing field.

A similar problem exists when incoming and stored enrolment records have identical source timestamps but different values.

Following Q10, the existing information should be preserved because the incoming record cannot be established as newer.

I considered using the conflict action for this situation. However, the available conflict reason refers specifically to role conflicts within the same file, which is not the problem being encountered.

I decided to use skip with stale_source as the closest available classification because the incoming information has not satisfied our requirement of being newer before replacing existing information.

Again, this is an imperfect mapping because the brief defines stale information as older rather than equally recent. The internal diagnostic should explicitly identify an equal-timestamp inconsistency instead of incorrectly describing the record as older.

For personal information inconsistencies, the revised policy established in Q8 will apply.

Differences in names across separate courses should not introduce an additional enrolment rejection rule. The person's information should be resolved independently, and any unresolved name inconsistency should be reported as a warning.

An otherwise valid enrolment should retain its appropriate create, update or unchanged classification.

I decided to separate the internal representation of validation failures, conflicts and warnings from the external CLI reason code contract.

Internally, the application should retain accurate information about what failed, which field was affected and why. The CLI adapter should translate applicable errors into the permitted reason codes without changing the underlying business decision.

Q12 is the authoritative validation precedence. Mapping unsupported roles and statuses to missing_field must not promote them above actual missing fields or invalid email addresses in that order.

When JSON output is requested, additional diagnostic information should be written separately to standard error rather than added to the required JSON response on standard output.

The web interface and rejected record report are not subject to the same restricted JSON structure and should therefore provide more precise explanations.

This approach allows the application to remain compatible with the explicitly defined CLI interface without losing accurate diagnostic information or introducing additional rejection rules.

Ideally, the business should clarify the expected reason codes for unsupported values and equal-timestamp inconsistencies. I would recommend introducing dedicated reason codes for these cases if changes to the contract are permitted.

Until then, the chosen mappings should be treated as documented compatibility decisions rather than universally correct descriptions of the underlying errors.

---

**Q: 14. How should ambiguous or nonexistent local timestamps be handled?**

**D:** Interpret incoming timestamps using the Pacific/Auckland timezone and convert them to UTC before comparison and persistence.

Reject invalid calendar dates, malformed timestamps, ambiguous local timestamps and nonexistent local timestamps with the bad_date reason.

Do not silently adjust timestamps or select a timezone offset when the source does not provide enough information to determine the intended instant.

**E:** The brief states that incoming timestamps represent local time in Pacific/Auckland and do not include timezone offsets.

This introduces ambiguity because Pacific/Auckland observes daylight saving time.

When daylight saving time begins, the local clock moves forward, resulting in a period of local time that does not exist.

When daylight saving time ends, the local clock moves backward, resulting in a period of local time that occurs twice.

During the repeated period, the same local timestamp can represent two different UTC timestamps. Since the source does not provide an offset, there is no reliable way to determine which occurrence was intended.

I considered relying entirely on PHP's date and timezone handling. However, date parsers may automatically adjust invalid calendar dates or nonexistent local times instead of rejecting them. They may also select one of the possible offsets for an ambiguous timestamp.

Although this would simplify implementation, the resulting timestamp could differ from the one intended by the source system.

This is particularly important because timestamps are not used solely for displaying enrolment dates. The source_updated_at value determines whether incoming information is eligible to overwrite existing information.

An incorrectly interpreted timestamp could cause newer information to be classified as stale or allow older information to overwrite newer stored data.

I considered automatically selecting either the earlier or later UTC interpretation for ambiguous timestamps. However, neither option can be established as correct using the available source information.

Choosing one consistently would make the implementation deterministic, but it would not guarantee that the resulting timestamp was accurate.

I also considered automatically adjusting nonexistent local times to the next valid time. However, this would effectively modify source information without knowing whether that adjustment reflects the intended value.

I decided to reject these timestamps rather than introduce potentially incorrect temporal information into the database.

Timestamp validation should therefore verify:

- The input conforms to an accepted ISO-8601 local timestamp format.
- The calendar date and time are valid.
- The timestamp does not contain an unexpected timezone offset.
- The local time exists within Pacific/Auckland.
- The local time corresponds to exactly one UTC instant.

A simple parse-and-format comparison can help detect dates that PHP silently adjusts, but it is not sufficient to identify ambiguous local times. Timezone transition information must also be considered.

Timezone conversion should use the timezone database rather than hard-coded UTC offsets or daylight saving transition dates.

Once successfully validated, timestamps should be converted to UTC before performing date range comparisons, duplicate timestamp comparisons, stale data checks or persistence.

This policy may reject timestamps that a source system considers legitimate during daylight saving transitions. However, without an explicit offset or another mechanism for distinguishing between repeated local times, the importer cannot reliably determine the intended instant.

If such timestamps need to be supported, I would recommend that the source system provide UTC timestamps or ISO-8601 timestamps with explicit timezone offsets.

I believe rejecting ambiguous temporal information is preferable to silently accepting potentially incorrect values, particularly when those values influence data integrity and conflict resolution.

---

**Q: 15. Are temporary database staging operations allowed during a dry run?**

**D:** Allow the use of session-scoped PostgreSQL temporary tables during a dry run, provided that no persistent application data or permanent database structures are modified.

Both dry runs and actual imports should use the same staging, validation and classification logic. They should only differ in whether the resulting changes are applied to permanent storage.

Temporary staging data should be discarded when the operation finishes or fails.

**E:** The brief requires that a dry run must not modify the database. However, it does not distinguish between persistent database modifications and temporary computational storage.

There are several requirements that make processing records individually insufficient.

For example, a valid record near the beginning of a CSV could become a conflict because of another record near the end of the file. We need to consider the entire dataset before determining which records are eligible for persistence.

At the same time, the application must process 200,000 records within a PHP memory limit of 128 MB.

I considered keeping the incoming records and their classification results in PHP memory. Although this would avoid database staging operations, memory consumption would increase with the number of records being processed and could exceed the specified limit.

I also considered using temporary files to store intermediate results. This would reduce PHP memory consumption and avoid database writes entirely. However, efficiently grouping records, detecting duplicates, identifying conflicts and comparing them against existing database records would require additional processing logic.

Another option was to use permanent staging tables. This would allow preview results to remain available across separate HTTP requests, but it would also introduce persistent database modifications during preview operations, along with additional cleanup and lifecycle management requirements.

I decided to use PostgreSQL temporary tables because they allow us to reuse the database's existing capabilities for grouping, indexing, joining and comparing records without introducing a separate data processing mechanism.

Temporary staging tables should preserve individual input records and their original row numbers. They should not enforce the same uniqueness constraints as permanent enrolment tables because duplicate and conflicting records must remain available for classification.

The incoming CSV should be read incrementally and inserted into staging using bounded batches or an appropriate bulk-loading mechanism.

Classification and database comparisons can then be performed using set-based operations instead of repeatedly querying the database for each input record.

I also considered implementing a dry run by performing the entire import inside a transaction and rolling it back afterward. However, this would execute unnecessary persistence operations and could introduce side effects that are not necessarily reversed by a rollback, such as consumed sequence values.

A dry run should determine what would happen without executing the permanent persistence operations in the first place.

The limitation of using temporary tables is that they are scoped to a database session. They cannot be relied upon to retain preview results across separate HTTP requests.

For the web interface, the uploaded file and any necessary preview metadata should therefore be retained in temporary application storage. The staging data can be reconstructed when the import is applied.

I acknowledge that creating and populating temporary tables still constitutes database operations. My interpretation of the dry-run requirement is that it prohibits persistent modifications rather than temporary computational storage.

If the requirement prohibits all database writes, including temporary tables, an alternative disk-backed staging mechanism would need to be considered.

I believe the proposed approach provides a reasonable balance between specification compliance, memory efficiency, maintainability and consistent behaviour across the application's entry points.

The dry-run guarantee should be verified through automated tests that compare persistent database contents, permanent schema structures and permanent sequence state before and after execution. Dry runs must not automatically create the permanent schema. Temporary staging must remain available on the same connection until classification and result generation finish, then be explicitly cleaned up or discarded when the connection closes, including on failure. PHP memory use must also remain bounded when retrieving classification results, generating previews, calculating fingerprints and serializing CLI JSON or rejects.csv, not just when reading the input.

---

**Q: 16. How do we ensure the applied changes match the reviewed preview?**

**D:** Associate each preview with the exact uploaded file and a deterministic representation of the proposed changes calculated against a consistent view of the database.

Before applying an import, reconstruct the staging data and recalculate the proposed changes using the same import logic.

Use a PostgreSQL transaction with READ COMMITTED isolation and an exclusive transaction-scoped advisory lock, using a common lock key across all import entry points, to coordinate concurrent imports.

The advisory lock must be acquired before reading the persistent records used for the final diff calculation. The final comparison, preview verification and persistence operations must occur within the same protected transaction.

If the recalculated changes differ materially from the reviewed preview, refuse to apply the import and require a new preview.

**E:** The brief requires users to inspect proposed changes before they are applied. It also requires concurrent imports to be handled without corrupting data.

These requirements are related because the database may change after a preview has been generated but before the user confirms the import.

For example, two users could upload separate files containing different versions of the same enrolment.

Both users could initially receive a preview indicating that an enrolment needs to be created or updated. If the first user applies their import, the second user's preview may no longer accurately describe what will happen.

This introduces a time-of-check to time-of-use problem. The conditions observed when generating the preview may no longer be true when the operation is executed.

I considered applying the exact operations calculated during preview without performing another comparison. Although this would avoid repeating some processing, it could overwrite newer information or apply changes based on an outdated database state.

I also considered holding a database transaction or lock open from the moment a preview is generated until the user confirms the import.

However, the user could spend an indefinite amount of time reviewing the preview. Holding database resources during this period would unnecessarily block other operations and could reduce application availability.

I decided that previews should not hold database transactions or locks while waiting for user confirmation.

Instead, the application should retain the uploaded file in temporary storage and associate it with a preview token.

The preview metadata should include a content hash of the uploaded file and a deterministic fingerprint of the proposed changes.

The content hash establishes whether the uploaded file has changed, while the fingerprint establishes whether the proposed database changes remain consistent with what the user reviewed.

A file hash alone is insufficient because the uploaded file could remain unchanged while the database state changes.

Similarly, comparing only the number of creates, updates, unchanged records, skipped records and conflicts would not be sufficient. Two previews could have identical summary counts while affecting different records or proposing different values.

The fingerprint should therefore account for:

- The identities of affected records.
- Individual row classifications and reasons.
- Relevant existing and proposed enrolment values.
- Existing and proposed source timestamps.
- Associated person-level changes.
- Relevant validation details and warnings presented during preview.

The fingerprint should be generated deterministically using a stable ordering and consistent representation of values. It should also be calculated incrementally where possible to avoid loading the complete diff into PHP memory.

The initial preview should be calculated against a consistent database snapshot. If multiple queries are required to generate the diff, REPEATABLE READ isolation can be used during preview generation to ensure that those queries observe the same persistent database state.

This transaction should end when preview generation is complete rather than remain open while the user reviews the results.

When the user requests application, the system should verify the preview token and file integrity, reconstruct the staging data and recalculate the proposed changes.

I considered several concurrency control mechanisms.

Row-level locking would allow greater concurrency when imports affect unrelated records. However, an import can affect multiple enrolments and shared person records, including records that do not yet exist. Coordinating all relevant locks would introduce additional complexity and potential deadlock scenarios.

Serializable transaction isolation is another option, but transactions may need to be retried when PostgreSQL detects incompatible concurrent operations.

I decided to use an exclusive transaction-scoped PostgreSQL advisory lock (pg_advisory_xact_lock, not its shared-lock variant) to serialize the final application phase of imports.

Parsing, normalisation, validation and within-file classification should be performed before acquiring the advisory lock wherever possible. These operations do not depend on the current persistent application data and therefore do not need to block other imports.

The protected application phase should follow this sequence:

1. Begin a transaction using READ COMMITTED isolation on the connection that owns the staging data.
2. Acquire the exclusive transaction-scoped import advisory lock using the common lock key.
3. For token-based imports, recheck server-controlled token validity, caller binding, expiry, consumption state and the hash of the exact staged file while holding the lock.
4. Read the current persistent person and enrolment records in statements executed after lock acquisition.
5. Recalculate the final diff and person-level changes.
6. For token-based imports, compare the recalculated fingerprint against the reviewed preview. Abort if it differs or the token is no longer valid.
7. Apply the eligible person and enrolment changes. Verify that persistence matches the calculated plan.
8. For token-based imports, record successful token consumption atomically with the application changes.
9. Commit the transaction, automatically releasing the advisory lock. Roll back on failure, including any uncommitted token consumption.

The choice of transaction isolation is important.

If an import establishes a persistent database snapshot before waiting for another import to release the advisory lock, that snapshot could become outdated before the waiting import is allowed to proceed.

Using READ COMMITTED isolation and acquiring the advisory lock before reading the persistent application records ensures that subsequent queries can observe changes committed by the preceding import.

Although READ COMMITTED does not inherently provide a transaction-wide consistent snapshot, the advisory lock prevents other cooperating import processes from modifying the relevant persistent data during the protected application phase.

All entry points capable of applying an import must use the same locking protocol and advisory lock key. Concurrency protection should therefore be implemented within the shared import core rather than independently within the CLI, HTTP API or web interface.

Database constraints and timestamp-aware persistence operations should remain in place as additional safeguards. Advisory locking coordinates cooperating import processes, but it does not replace database-level integrity guarantees.

If an unexpected persistence conflict indicates that the reviewed changes can no longer be applied as calculated, the transaction should be rolled back rather than silently applying a different set of changes.

Person and enrolment changes must be applied within the same transaction. Any persistence failure should cause the complete transaction to roll back.

The limitation of this approach is that only one import can perform its protected application phase at a time. However, considering the scope of the application, I believe the reduced implementation complexity justifies this trade-off.

Another limitation is that advisory locks are cooperative. External database writers that do not follow the same locking protocol are not automatically prevented from modifying data.

If direct external modifications to the application tables are expected, additional concurrency controls would need to be considered.

The preview token should have a limited lifetime, be associated with the originating session or caller where applicable, and be invalidated after successful application. Checking token validity only before acquiring the advisory lock would allow concurrent requests to reuse the same token. Token-based applies should therefore record consumption in the same database transaction as the import, for example using a unique token digest in a small consumption ledger. Preview creation itself need not write persistent database metadata; the preview file and fingerprint can remain in private temporary application storage. A failed transaction must not consume the token. Temporary files, preview metadata and expired consumption records should be cleaned up when they are no longer required, without allowing expired tokens to become valid again.

The preview token and its associated fingerprint should be verified using server-controlled metadata rather than trusting proposed changes supplied by the client.

This policy should apply to the web interface and any HTTP or MCP operation that requires a previously generated preview.

For a direct CLI import without a separate confirmation step, the same classification, locking and transactional persistence logic should be used, but a previously issued preview token is not required.

I believe this approach preserves the purpose of the preview without unnecessarily holding database resources while waiting for user input.

It also ensures that concurrency protection applies to the complete business decision being executed rather than merely protecting individual database writes.

---

## Additional Input Handling Decisions

The brief requires graceful handling of messy input but does not fully specify its format and normalisation policies. The following decisions establish predictable defaults without adding new enrolment business rules.

- **Email:** Trim surrounding whitespace and lowercase the address before validation and identity comparison. Do not repair malformed addresses or infer missing components. Treat case-insensitive email identity as an explicit application assumption; do not remove dots or plus-address suffixes.
- **Course code:** Trim surrounding whitespace and preserve case. Treat differently capitalised course codes as distinct unless the source system establishes case-insensitive identity.
- **Role and status:** Trim surrounding whitespace and lowercase before validating against the permitted values. Do not infer unsupported values or map them to defaults.
- **CSV headers:** Resolve required columns by header name rather than position. Ignore unrecognised columns, accept a UTF-8 BOM at the start of the file, and reject missing or duplicate required headers as structural errors.
- **Malformed CSV:** Reject an individual malformed record if its boundaries and row number can be reliably determined. If parsing cannot reliably recover record boundaries, fail the import without permanent changes. For a recoverable record with missing required values, use missing_field; other recoverable structural row errors without a dedicated CLI code use skip / missing_field as a documented compatibility mapping, with an accurate internal malformed-record diagnostic.
- **Date ranges:** Allow equal start and end timestamps because the end does not precede the start. Apply Q14 before comparing dates.
- **Row numbering:** Use one-based logical CSV data-record numbers, excluding the header, rather than physical text line numbers. Quoted multiline fields must not shift subsequent record numbers.
- **Large results:** Paginate web previews and stream CLI JSON and rejected-record CSV output using bounded result retrieval. Preserve the exact JSON contract and deterministic source row order. Do not accumulate all input rows, diagnostics or output rows in PHP memory.

These defaults are interpretations of the unspecified input behaviour and should be covered by automated tests.