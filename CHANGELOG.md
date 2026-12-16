<!--
  - SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Change Log
All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](http://keepachangelog.com/)
and this project adheres to [Semantic Versioning](http://semver.org/).

## [Unreleased]

## 4.3.0 - 2026-12-15

### Added
- Search chat messages from the sidebar and jump to the newest matching message when opening a result @danafon [#744](https://github.com/nextcloud/assistant/pull/744)
- Return the title and session id of an assignment and allow renaming it @vyacheslavhulyaev-glitch [#751](https://github.com/nextcloud/assistant/pull/751)
- Add a 'notify' user option for assignments @marcelklehr [#763](https://github.com/nextcloud/assistant/pull/763)
- Add admin MCP server presets and an only-presets mode, with a UI to manage them @vyacheslavhulyaev-glitch [#765](https://github.com/nextcloud/assistant/pull/765)
- Accept video files for transcription and subtitles @danafon [#766](https://github.com/nextcloud/assistant/pull/766)
- Add a "Chat about this" button to scheduled task runs, which starts a chat with the run's output and files @danafon [#768](https://github.com/nextcloud/assistant/pull/768)
- Add a chat welcome screen with greeting and suggestion cards @karlitschek @julien-nc [#769](https://github.com/nextcloud/assistant/pull/769)
- Show the MCP URL in the personal settings @marcelklehr [#798](https://github.com/nextcloud/assistant/pull/798)
- Show on a confirmed agent action card what it sends or sets and the items it changes @danafon [#801](https://github.com/nextcloud/assistant/pull/801)

### Changed
- Use vite 8, update npm packages and get a much faster build @julien-nc [#846](https://github.com/nextcloud/assistant/pull/846)

### Fixed
- Delete scheduled tasks and their sessions together @funana777 [#752](https://github.com/nextcloud/assistant/pull/752)
- Send typed < and > in a task field as typed instead of turning them into HTML @borkan82 [#797](https://github.com/nextcloud/assistant/pull/797)
- Let a scheduled task run be cancelled, keep answered confirmations answered and start retried scheduled runs fresh @danafon [#800](https://github.com/nextcloud/assistant/pull/800)
- Respect the app group restriction everywhere: only advertise capabilities, load scripts and dispatch reference events for users the app is enabled for @julien-nc [#848](https://github.com/nextcloud/assistant/pull/848)
- Respect the download permission of shared files and pick the mount that shows their content @vyacheslavhulyaev-glitch [#849](https://github.com/nextcloud/assistant/pull/849)
- Respect the download permission of shared skill files and list skills without caching their visibility @vyacheslavhulyaev-glitch [#855](https://github.com/nextcloud/assistant/pull/855)

## 4.2.0 - 2026-11-26

### Added
- Add a task output file info endpoint and show names of input and output files in the result view and task list @WSHAPER [#721](https://github.com/nextcloud/assistant/pull/721)
- Add audit logs when admin settings are changed @julien-nc [#727](https://github.com/nextcloud/assistant/pull/727)
- Show the item count and reversibility of pending agent actions in the confirmation dialog @marcelklehr [#732](https://github.com/nextcloud/assistant/pull/732)
- Add a custom per-user system prompt setting, which admins can turn off @marcelklehr [#733](https://github.com/nextcloud/assistant/pull/733)
- Show buttons to open the skills and memory folders in the chat view @marcelklehr [#734](https://github.com/nextcloud/assistant/pull/734)
- Automatically generate chat session titles @marcelklehr [#740](https://github.com/nextcloud/assistant/pull/740)
- Show agent action details in a pop-up instead of an expanding card @danafon [#745](https://github.com/nextcloud/assistant/pull/745)
- Expose the user's agent memory and skills in the user settings in the Assistant tab @danafon [#748](https://github.com/nextcloud/assistant/pull/748)
- Add assignment-specific prompt instruction admin and user settings and write assignment output in the user-configured language @marcelklehr [#750](https://github.com/nextcloud/assistant/pull/750)
- Remember the last chat and scheduled tasks session @marcelklehr [#753](https://github.com/nextcloud/assistant/pull/753)
- Allow custom user-defined MCP servers gated by an admin setting @marcelklehr [#757](https://github.com/nextcloud/assistant/pull/757)

### Changed
- Update the display names of agent information sources @marcelklehr [#739](https://github.com/nextcloud/assistant/pull/739)
- Capitalize "Nextcloud" and add translator context @rakekniven [#749](https://github.com/nextcloud/assistant/pull/749)

### Fixed
- Don't say there are no scheduled tasks when there are some @marcelklehr [#736](https://github.com/nextcloud/assistant/pull/736)
- Validate assignment recurrence rules on save and explain 400 errors @vyacheslavhulyaev-glitch [#741](https://github.com/nextcloud/assistant/pull/741)
- Keep the file extension derived from the mimetype in the task output download filename @julien-nc [#747](https://github.com/nextcloud/assistant/pull/747)
- Scope chat session access and task results to the session owner @funana777 @julien-nc [#754](https://github.com/nextcloud/assistant/pull/754)

## 4.1.0 - 2026-10-26

### Added
- Display the task's current position in the processing queue (generic form and chat) @julien-nc [#614](https://github.com/nextcloud/assistant/pull/614)
- Display the impulse radius and updated dialog for pending destructive agent actions @edward-ly @marcelklehr [#661](https://github.com/nextcloud/assistant/pull/661)
- Allow cancelling the response generation in the chat @WSHAPER [#696](https://github.com/nextcloud/assistant/pull/696)
- Offer a notification when a chat reply is ready @WSHAPER [#697](https://github.com/nextcloud/assistant/pull/697)
- Mass deletion of conversations @WSHAPER [#680](https://github.com/nextcloud/assistant/pull/680)
- Add chevron icons to task type categories in the selector @julien-nc [#687](https://github.com/nextcloud/assistant/pull/687)
- Allow the assistant data folder name to be configured server-wide and from the settings pages @bakiburakogun [#632](https://github.com/nextcloud/assistant/pull/632)

### Changed
- Pass the chat user instructions to the Context Agent @vyacheslavhulyaev-glitch [#709](https://github.com/nextcloud/assistant/pull/709)
- Migrate off OCA.Viewer in favour of @nextcloud/viewer @julien-nc [#670](https://github.com/nextcloud/assistant/pull/670)

### Fixed
- Guard agency_conversation_token on its own column name in the migration @julien-nc [#716](https://github.com/nextcloud/assistant/pull/716)
- Handle tasks processed twice in ChattyLLM @julien-nc [#712](https://github.com/nextcloud/assistant/pull/712)
- Correctly create the node given to the viewer by getting it via WebDAV @julien-nc [#675](https://github.com/nextcloud/assistant/pull/675)
- Prevent the file upload cancelation from bubbling and closing the assistant @julien-nc [#672](https://github.com/nextcloud/assistant/pull/672)
- Properly clean up when closing the chat while it is streaming and avoid log spam from ignored push notifications @julien-nc [#673](https://github.com/nextcloud/assistant/pull/673)
- Avoid edge cases that lead to incorrect progress values in the UI @julien-nc [#685](https://github.com/nextcloud/assistant/pull/685)
- Use context.fileid instead of context.data.id to prevent a type error in AI image generation @seriAlizations [#684](https://github.com/nextcloud/assistant/pull/684)
- Improve mimetype detection when serving, saving and generating a preview of a task output file @julien-nc [#660](https://github.com/nextcloud/assistant/pull/660)
- Correctly order messages when getting the system prompt one, improve the query by applying a role filter @julien-nc [#633](https://github.com/nextcloud/assistant/pull/633)
- Revert the primeui major version upgrade @kyteinsky [#629](https://github.com/nextcloud/assistant/pull/629)
- Switch to the flat eslint config, fix all eslint issues and warnings @julien-nc [#626](https://github.com/nextcloud/assistant/pull/626)

## 4.0.0 - 2026-08-04

### Breaking Changes 
- drops support for NC<35

### Added
- Assignments @marcelklehr [#522](https://github.com/nextcloud/assistant/pull/522), [#539](https://github.com/nextcloud/assistant/pull/539), [#558](https://github.com/nextcloud/assistant/pull/558), [#561](https://github.com/nextcloud/assistant/pull/561), [#567](https://github.com/nextcloud/assistant/pull/567), [#586](https://github.com/nextcloud/assistant/pull/586), [#587](https://github.com/nextcloud/assistant/pull/587), [#588](https://github.com/nextcloud/assistant/pull/588); @lukasdotcom [#550](https://github.com/nextcloud/assistant/pull/550)
- Streaming responses @julien-nc [#545](https://github.com/nextcloud/assistant/pull/545)
- Support for NC35 @janepie [#549](https://github.com/nextcloud/assistant/pull/549)
- a nice label for mcp_ tools @marcelklehr [#581](https://github.com/nextcloud/assistant/pull/581)
- Capture and display reasoning content @julien-nc [#595](https://github.com/nextcloud/assistant/pull/595)
- expose the assistant folder's path in an api @kyteinsky [#582](https://github.com/nextcloud/assistant/pull/582)
- Audio translation @julien-nc [#601](https://github.com/nextcloud/assistant/pull/601)
- improve button for text outputs to allow for iteration @lukasdotcom [#596](https://github.com/nextcloud/assistant/pull/596)
- Subtitles file action @edward-ly [#577](https://github.com/nextcloud/assistant/pull/577)
- context agent skills endpoints and admin settings @kyteinsky [#594](https://github.com/nextcloud/assistant/pull/594)
- multimodal chat @lukasdotcom [#602](https://github.com/nextcloud/assistant/pull/602) 

### Fixed
- Repair malformed utf-8 obtained when parsing PDFs @julien-nc [#569](https://github.com/nextcloud/assistant/pull/569)

### Changed
- added find_person_in_users to tool list @janepie [#535](https://github.com/nextcloud/assistant/pull/535)
- Improve empty content message @marcelklehr [#563](https://github.com/nextcloud/assistant/pull/563)
- Use the current date by default for new messages and new sessions @julien-nc [#568](https://github.com/nextcloud/assistant/pull/568)
- Give more feedback to user @marcelklehr [#576](https://github.com/nextcloud/assistant/pull/576)
- Make the text input larger by default @lukasdotcom [#590](https://github.com/nextcloud/assistant/pull/590)
- Delete chat messages and assignments when user is deleted @lukasdotcom [#604](https://github.com/nextcloud/assistant/pull/604) 
- show user facing exception for message generation in ChattyLLM @lukasdotcom [#608](https://github.com/nextcloud/assistant/pull/608) 
- render markdown in TextInput output @n-iv [#540](https://github.com/nextcloud/assistant/pull/540) 
- use extended markdown for all NcRichText [#613](https://github.com/nextcloud/assistant/pull/613) 
- some translated strings @rakekniven [#617](https://github.com/nextcloud/assistant/pull/617) 
- small UI changes @marcoambrosini [#559](https://github.com/nextcloud/assistant/pull/559) 
- avoid mime_content_type warning on wrapped streams @olddude2 [#592](https://github.com/nextcloud/assistant/pull/592) 
- updated dependencies

## 3.5.0 2026-07-17

### Added
- Delete chat messages and assignments when user is deleted @janepie @lukasdotcom [#606](https://github.com/nextcloud/assistant/pull/606)

## 3.4.3 - 2026-05-26

### Fixed
- use UnknownNotificationException instead of Activity one @janepie [#552](https://github.com/nextcloud/assistant/pull/552)

## 3.4.2 - 2026-05-21

### Fixed
- correctly set the z-index @julien-nc [#547](https://github.com/nextcloud/assistant/pull/547)
- use UnknownActivityException instead of InvalidArgumentException in Notifier @janepie [#544](https://github.com/nextcloud/assistant/pull/544)
- translate UI issues @janepie [#536](https://github.com/nextcloud/assistant/pull/536)
- title UI issues @janepie [#524](https://github.com/nextcloud/assistant/pull/524)
- Prevent opening the assistant dialog multiple times @julien-nc [#523](https://github.com/nextcloud/assistant/pull/523)


### Changed
- updated dependencies @janepie [#548](https://github.com/nextcloud/assistant/pull/548)
- added strings for new mail tools @janepie [#525](https://github.com/nextcloud/assistant/pull/525)

## 3.4.1 - 2026-05-04

### Fixed
- l10n: Use "teams" instead of the old "circles" @marcelklehr [#514](https://github.com/nextcloud/assistant/pull/514)
- UI issues @julien-nc [#519](https://github.com/nextcloud/assistant/pull/519)
- remove the dailog border @julien-nc [#520](https://github.com/nextcloud/assistant/pull/520)

## 3.4.0 - 2026-04-27

### Added
- Make the modal non modal @julien-nc [#507](https://github.com/nextcloud/assistant/pull/507)
- Upload files on drop in MediaField and ListOfMediaField @julien-nc [#435](https://github.com/nextcloud/assistant/pull/435)
- Show provider information in the UI @zainabnaseer1164 [#483](https://github.com/nextcloud/assistant/pull/483)

### Changed
- Extend the list of translated tool labels and associated icons @marcelklehr [#509](https://github.com/nextcloud/assistant/pull/509)
- updated dependencies
- Put provider names in a popover @julien-nc [#501](https://github.com/nextcloud/assistant/pull/501)
- Less task deletion @julien-nc [#498](https://github.com/nextcloud/assistant/pull/498)
- lazy loading appconfigs @janepie [#478](https://github.com/nextcloud/assistant/pull/478)

### Fixed
- trigger assistant icon animation on keyboard focus @bigcat88 @janepie [#462](https://github.com/nextcloud/assistant/pull/462)
- hide "Generate image" file menu action when no provider available @bigcat88 [#460](https://github.com/nextcloud/assistant/pull/460)
- normalize millisecond timestamps in chat API @bigcat88 [#463](https://github.com/nextcloud/assistant/pull/463)
- Fix chat message avatar @julien-nc [#496](https://github.com/nextcloud/assistant/pull/496)
- Fix modal being too large in narrow screens @julien-nc [#490](https://github.com/nextcloud/assistant/pull/490)


## 3.3.0 - 2026-02-19

### Added

### Changed

- Expose task categories in getAvailableTaskTypes @janepie [#450](https://github.com/nextcloud/assistant/pull/450)
- Make the notecards about missing features less alarming @julien-nc [#436](https://github.com/nextcloud/assistant/pull/436)
- Update screenshots in user docs and add memories @janepie [#455](https://github.com/nextcloud/assistant/pull/455)
- Restrict the task type list when invoking the assistant from the picker @julien-nc [#457](https://github.com/nextcloud/assistant/pull/457)
- Only get the tasks of the current user when checking message/title generation tasks @julien-nc [#467](https://github.com/nextcloud/assistant/pull/467)

### Fixed

- Fix(ChattyLLM): Fix title generation to work with languages other than english @marcelklehr [#451](https://github.com/nextcloud/assistant/pull/451)
- Make summary service appId for the task specific @janepie [#456](https://github.com/nextcloud/assistant/pull/456)
- Fix breaking change with file actions in nextcloud/files 4.0.0 @julien-nc [#457](https://github.com/nextcloud/assistant/pull/457)

## 3.2.0 - 2026-01-28

### Added 
- Add support for Nextcloud 34 @marcelklehr [#448](https://github.com/nextcloud/assistant/pull/448)
- add chat memories without delay by adding raw chats @janepie [#446](https://github.com/nextcloud/assistant/pull/446)

### Changed
- Format all Chat output in Markdown @ericfischereu [#431](https://github.com/nextcloud/assistant/pull/431)
- Pin actions with full hash @julien-nc [#445](https://github.com/nextcloud/assistant/pull/445)


## 3.1.0 - 2026-01-15

### Added 
- Implement memories @marcelklehr [#422](https://github.com/nextcloud/assistant/pull/422)

### Fixed
- Use userFacingErrorMessage from TaskProcessing API if available @marcelklehr [#441](https://github.com/nextcloud/assistant/pull/441)

## 3.0.0 – 2026-01-08

### Added

- Add buttons to suggest agency tools @marcelklehr [#424](https://github.com/nextcloud/assistant/pull/424)

### Fixed

- Adjust to the breaking changes in nc/files @julien-nc [#428](https://github.com/nextcloud/assistant/pull/428)

## 2.12.0 – 2025-12-17

### Added
- More AI warnings @marcelklehr [#425](https://github.com/nextcloud/assistant/pull/425)

### Changed
- Gracefully handle scheduling errors in the UI @julien-nc [#426](https://github.com/nextcloud/assistant/pull/426)

### Fixed
- use new composable for relative time @janepie [#429](https://github.com/nextcloud/assistant/pull/429)

## 2.11.0 – 2025-12-09

### Added
- Add system tags to AI generated files @marcelklehr [#406](https://github.com/nextcloud/assistant/pull/406)

### Fixed
- Version number in the file action response is now a float @julien-nc [#414](https://github.com/nextcloud/assistant/pull/414)
- Fix audio recording and deal with audio watermarking in sub tasks @julien-nc [#413](https://github.com/nextcloud/assistant/pull/413)
- error handling for last used task type @janepie [#419](https://github.com/nextcloud/assistant/pull/419)


## 2.10.0 – 2025-12-02

### Added
- [settings] Use new components @julien-nc [#393](https://github.com/nextcloud/assistant/pull/393)
- Limit the number of text input characters in the UI and the backend @julien-nc [#411](https://github.com/nextcloud/assistant/pull/411)
- Save the last selected task type when switching @julien-nc [#402](https://github.com/nextcloud/assistant/pull/402)


### Fixed
- Register the sticker reference provider only if the related task type is available @julien-nc [#391](https://github.com/nextcloud/assistant/pull/391)
- reinitialize inputs on New Task button click @rroma [#395](https://github.com/nextcloud/assistant/pull/395)
- Fix wrong prop type for informationSourceNames in the chat UI @julien-nc [#390](https://github.com/nextcloud/assistant/pull/390)

### Changed
- [declarative-ui] Adjust the response value of the file action endpoint 
 @julien-nc [#392](https://github.com/nextcloud/assistant/pull/392)
- updated npm and composer dependencies

## 2.9.0 – 2025-10-15

### Added
- Hooks for each of the Assistant file actions (summarize, stt and tts) @julien-nc [#344](https://github.com/nextcloud/assistant/pull/344)
- Filter out task types that are declared as internal with the new IInternalTaskType @julien-nc [#372](https://github.com/nextcloud/assistant/pull/372)
- App added to AI app store category @janepie [#368](https://github.com/nextcloud/assistant/pull/368)
- respect reduced-motion settings @janepie [#365](https://github.com/nextcloud/assistant/pull/365)
- Pulse animation for Assistant icon @ marcoambrosini [#360](https://github.com/nextcloud/assistant/pull/360)

### Fixed
- Check if ContextAgentInteraction exists (fixes Assistant on NC30) @julien-nc [#378](https://github.com/nextcloud/assistant/pull/378)
- set min-height on modal to prevent size jump @cnaples79 [#371](https://github.com/nextcloud/assistant/pull/371)
- Fix smartpicker visibility @julien-nc [#363](https://github.com/nextcloud/assistant/pull/363)

## 2.8.0 – 2025-09-09

### Changed

- Add support for Nextcloud 33

### Fixed

- Fix stop polling when needed @julien-nc [#356](https://github.com/nextcloud/assistant/pull/356)

## 2.7.1 – 2025-09-05

### Fixed

- Prevent accessing array index on null @julien-nc [#351](https://github.com/nextcloud/assistant/pull/351)

## 2.7.0 – 2025-09-05

### Changed

- Rename ai settings to assistant @lukasdotcom [#333](https://github.com/nextcloud/assistant/pull/333)
- Improve sticker generation @lukasdotcom [#331](https://github.com/nextcloud/assistant/pull/331)
- Replace mdi download icon with Material Symbols variant @AndyScherzinger [#348](https://github.com/nextcloud/assistant/pull/348)
- Improve style and use new assistant components @julien-nc [#349](https://github.com/nextcloud/assistant/pull/349)

### Fixed

- Only show the group file action if necessary @julien-nc [#342](https://github.com/nextcloud/assistant/pull/342)

## 2.6.1 – 2025-08-09

### Fixed

- Fix adding attachments and sources with notNull=true and no default value making the migration crash for postgres @julien-nc [#335](https://github.com/nextcloud/assistant/pull/335)

## 2.6.0 – 2025-08-07

### Added
- Audio chat for the Chat UI @julien-nc [#292] (https://github.com/nextcloud/assistant/pull/292)
- Param in openAssistantForm to restrict which task types are displayed @julien-nc [#287] (https://github.com/nextcloud/assistant/pull/287)
- Categories and icons for task types @lukasdotcom [#311] (https://github.com/nextcloud/assistant/pull/311)
- File actions for text, audio and markdown files @julien-nc [#312] (https://github.com/nextcloud/assistant/pull/312)
- UI hint when task is taking too long @lukasdotcom [#315] (https://github.com/nextcloud/assistant/pull/315)
- Generate image action in "New file" menu @andrey18106 [#322] (https://github.com/nextcloud/assistant/pull/322)
- Support for more file types to file actions @lukasdotcom [#326] (https://github.com/nextcloud/assistant/pull/326)
- Sticker generation smart picker @lukasdotcom [#323] (https://github.com/nextcloud/assistant/pull/323)
- AI hint in Chat with AI @lukasdotcom [#329] (https://github.com/nextcloud/assistant/pull/329)

### Changed
- Migrate to Vue 3 and nextcloud/vue 9 @julien-nc [#258] (https://github.com/nextcloud/assistant/pull/258)
- Use outline icons where it makes sense @julien-nc [#288] (https://github.com/nextcloud/assistant/pull/288)
- Improve error messages @marcelklehr [#242] (https://github.com/nextcloud/assistant/pull/242)
- updated php dependencies

### Fixed
- UI adjustments @julien-nc [#291] (https://github.com/nextcloud/assistant/pull/291)
- Chat user instruction handling @janepie [#297] (https://github.com/nextcloud/assistant/pull/297)
- explicitly set default sources when creating new session @hamza221 [295] (https://github.com/nextcloud/assistant/pull/295)
- Reset the assistant form when pollTask response is 404 @julien-nc [#320] (https://github.com/nextcloud/assistant/pull/320)
- do not set a default for longtext db fields @kyteinsky [#309] (https://github.com/nextcloud/assistant/pull/309)




## 2.5.0 – 2025-06-26

### Added

- Add warning if Context chat indexing is not complete yet @marcelklehr [#199](https://github.com/nextcloud/assistant/pull/199)
- Support importing the content of PDF files in text inputs @julien-nc [#204](https://github.com/nextcloud/assistant/pull/204)
- Task output file download link reference, open files in the Viewer @julien-nc [#228](https://github.com/nextcloud/assistant/pull/228) [#236](https://github.com/nextcloud/assistant/pull/236)
- Display expected task runtime when running @edward-ly [#220](https://github.com/nextcloud/assistant/pull/220)
- Information Source info in Chat UI @janepie [#230](https://github.com/nextcloud/assistant/pull/230)
- Custom translation input/output form @edward-ly [#232](https://github.com/nextcloud/assistant/pull/232)
- New task form layout with the history in a sidebar @edward-ly [#227](https://github.com/nextcloud/assistant/pull/227)
- Support for Context chat search (custom input/output form) @julien-nc [#241](https://github.com/nextcloud/assistant/pull/241)
- More agency tool descriptions @janepie [#261](https://github.com/nextcloud/assistant/pull/261)

### Changed

- Convert all chat endpoints to OCS ones @julien-nc [#207](https://github.com/nextcloud/assistant/pull/207)
- Use Psalm 6 @julien-nc [#219](https://github.com/nextcloud/assistant/pull/219)
- Automatic naming of output files based on mime type detection @julien-nc [#218](https://github.com/nextcloud/assistant/pull/218)
- Chatty UI: replace loading spinner with skeleton message @edward-ly [#226](https://github.com/nextcloud/assistant/pull/226)
- Schedule task on text prompt input submit event @edward-ly [#222](https://github.com/nextcloud/assistant/pull/222)
- Keep input prompt when switching task types @edward-ly [#238](https://github.com/nextcloud/assistant/pull/238)
- Change how small number inputs are rendered @julien-nc [#237](https://github.com/nextcloud/assistant/pull/237)
- Refactor information display in personal settings @edward-ly [#254](https://github.com/nextcloud/assistant/pull/254)
- Show loading screen in task area only @edward-ly [#256](https://github.com/nextcloud/assistant/pull/256)

### Fixed

- Use session id in retry generation in chatty llm @kyteinsky [#201](https://github.com/nextcloud/assistant/pull/201)
- Save Chat with AI as last task type @janepie [#206](https://github.com/nextcloud/assistant/pull/206)
- Do not overwrite default translation origin language @janepie [#205](https://github.com/nextcloud/assistant/pull/205)
- Override NcRichText link resolving to support markdown links in the chatty UI @julien-nc [#221](https://github.com/nextcloud/assistant/pull/221)
- Hide empty chat messages @janepie [#231](https://github.com/nextcloud/assistant/pull/231)
- Disappearing messages in the chatty UI @marcelklehr [#234](https://github.com/nextcloud/assistant/pull/234)
- Flashing loading placeholder when switching chat conversations @edward-ly [#235](https://github.com/nextcloud/assistant/pull/235)
- Style issues in personal settings @julien-nc [#244](https://github.com/nextcloud/assistant/pull/244)
- Issues when mixing the smart picker + the assistant modal + the viewer @julien-nc [#246](https://github.com/nextcloud/assistant/pull/246) [#253](https://github.com/nextcloud/assistant/pull/253)
- Assistant failed to load when text2text disabled but other task exists @lukasdotcom [#255](https://github.com/nextcloud/assistant/pull/255)
- Preserve inputs when switching task type only if it was text and it goes to a text field @julien-nc [#262](https://github.com/nextcloud/assistant/pull/262)

## 2.4.0 – 2025-02-25

### Changed

- Show image results full width @julien-nc [#183](https://github.com/nextcloud/assistant/pull/183)
- Use new assistant endpoint to download task output files with mimetype detection, use preview endpoint to display image results @julien-nc [#184](https://github.com/nextcloud/assistant/pull/184)
- Improve agency action confirmation style+design @julien-nc [#194](https://github.com/nextcloud/assistant/pull/194)

### Fixed

- Update npm pkgs to fix NcSelect with right-to-left languages @janepie [#185](https://github.com/nextcloud/assistant/pull/185)
- Make assistant modal 'dark' @janepie [#180](https://github.com/nextcloud/assistant/pull/180)
- Fix choose file button position with RTL languages @julien-nc [#186](https://github.com/nextcloud/assistant/pull/186)
- Fix UI issues for Context Chat @kyteinsky [#190](https://github.com/nextcloud/assistant/pull/190)
- Fix(regeneration): store task id in messages so the check endpoint can return a message ID @julien-nc [#188](https://github.com/nextcloud/assistant/pull/188)

## 2.3.0 – 2025-01-22

### Changed

- Save default target language & set detect_language as origin default @janepie @julien-nc [#167](https://github.com/nextcloud/assistant/pull/167)
- Hide ChatWithTools and ContextAgentInteraction task types @julien-nc [#172](https://github.com/nextcloud/assistant/pull/172)
- Add reuse compliance @AndyScherzinger [#163](https://github.com/nextcloud/assistant/pull/163)

### Fixed

- Fix config value types for some bools and ints we store @julien-nc [#174](https://github.com/nextcloud/assistant/pull/174)

## 2.2.0 – 2025-01-07

### Added

- Agency support @julien-nc [#169](https://github.com/nextcloud/assistant/pull/169)

### Changed

- Use Text2TextChat in the chatty UI when the Agency task type is not available @julien-nc [#169](https://github.com/nextcloud/assistant/pull/169)
- Switch to IAppConfig @julien-nc [#147](https://github.com/nextcloud/assistant/pull/147)
- Avoid anthropomorphism @marcelklehr [#148](https://github.com/nextcloud/assistant/pull/148)
- Add confirmation dialog before deleting a conversation @julien-nc [#160](https://github.com/nextcloud/assistant/pull/160)
- Allow to pass file ID or path as initial input text field value @julien-nc [#161](https://github.com/nextcloud/assistant/pull/161)

### Fixed

- Fix polling when switching sessions in the frontend, prevent scheduling multiple llm tasks for one session @julien-nc [#156](https://github.com/nextcloud/assistant/pull/156)
- Fix(notifier): check if task type is there before getting its name @julien-nc [#166](https://github.com/nextcloud/assistant/pull/166)

## 2.1.1 – 2024-10-09

### Added

- Add a personal settings section listing the configured backends @marcelklehr [#134](https://github.com/nextcloud/assistant/pull/134)

### Changed

- Report task ID in more failure messages @marcelklehr [#137](https://github.com/nextcloud/assistant/pull/137)

### Fixed

- Missing worker policy when launching assistant @smarinier [#139](https://github.com/nextcloud/assistant/pull/139)
- Incorrect task type prop set when trying again @julien-nc [#144](https://github.com/nextcloud/assistant/pull/144)
- Fix navigation icon color @julien-nc [#145](https://github.com/nextcloud/assistant/pull/145)

## 2.1.0 – 2024-09-30

### Added

- Add back buttons after launching a task @julien-nc [#131](https://github.com/nextcloud/assistant/pull/131)
- Close the task history item menu when canceling a task @julien-nc [#131](https://github.com/nextcloud/assistant/pull/131)
- Render context chat's the referenced source items @kyteinsky [#124](https://github.com/nextcloud/assistant/pull/124)

### Changed

- Migrate to vite build system @julien-nc [#125](https://github.com/nextcloud/assistant/pull/125)
- Switch audio recorder to extendable-media-recorder @julien-nc [#125](https://github.com/nextcloud/assistant/pull/125)

### Fixed

- Enable submit button without scope in context chat @kyteinsky [#128](https://github.com/nextcloud/assistant/pull/128)

## 2.0.4 – 2024-09-04

### Fixed

- Do not send the user's display name in the chat instruct prompts by default @julien-nc [#116](https://github.com/nextcloud/assistant/pull/116)
- Only show 2 digits for the task progress @julien-nc [#119](https://github.com/nextcloud/assistant/pull/119)
- Missing destructured param when calling openAssistantTask @julien-nc [#120](https://github.com/nextcloud/assistant/pull/120)
- Adjust to html header structure change in 31

## 2.0.3 – 2024-08-13

### Changed

- Show all task types inline @julien-nc [#109](https://github.com/nextcloud/assistant/pull/109)
- More links to docs @marcelklehr [#108](https://github.com/nextcloud/assistant/pull/108)

### Fixed

- Populate scopeList with scopeListMeta on select event @kyteinsky [#105](https://github.com/nextcloud/assistant/pull/105)
- More error log @marcelklehr [#107](https://github.com/nextcloud/assistant/pull/107)
- Don't require Admin access for Chat with AI @marcelklehr [#106](https://github.com/nextcloud/assistant/pull/106)
- Trim text values @julien-nc [#110](https://github.com/nextcloud/assistant/pull/110)
- Avoid colon in uploaded file names @julien-nc [#111](https://github.com/nextcloud/assistant/pull/111)

## 2.0.2 – 2024-07-26

### Added

- Support for Enum field type @julien-nc
- Support action buttons when opening a task with OCA.Assistant.openAssistantTask @julien-nc

### Changed

- Hide 'choose file' button in context chat input form @julien-nc

### Fixed

- Fix short input displayed when a task is scheduled @julien-nc
- Fix style issues in standalone page @julien-nc

## 2.0.1 – 2024-07-22

### Added

- Ability to cancel a task while waiting for results in the assistant @julien-nc [#97](https://github.com/nextcloud/assistant/pull/97)

### Changed

- Set min and max NC version to 30
- Switch from text processing to task processing API @julien-nc [#97](https://github.com/nextcloud/assistant/pull/97)
- UI/UX improvements @julien-nc [#97](https://github.com/nextcloud/assistant/pull/97)
- Avoid blocking a Php runner waiting for ChattyUI tasks to finish, poll in the frontend like the other task types @julien-nc [#97](https://github.com/nextcloud/assistant/pull/97)
- Get rid of the smart picker custom components, open the assistant instead @julien-nc [#97](https://github.com/nextcloud/assistant/pull/97)
- Simplify image generation, let users download or share result images directly in the assistant @julien-nc [#97](https://github.com/nextcloud/assistant/pull/97)
- Simplify the audio recorder and make it look more like the one in Talk @julien-nc [#97](https://github.com/nextcloud/assistant/pull/97)

## 1.1.0 – 2024-06-19

### Added

- Chatty UI @kyteinsky @julien-nc @marcelklehr [#86](https://github.com/nextcloud/assistant/pull/86)


## 1.0.9 – 2024-05-06

### Added

- support RTF files @julien-nc [#66](https://github.com/nextcloud/assistant/pull/66)
- new assistant standalone page @julien-nc [#72](https://github.com/nextcloud/assistant/pull/72)

### Changed

- use ITempManager instead of manually handling temp files @kyteinksy [#71](https://github.com/nextcloud/assistant/pull/71)

### Fixed

- fix audio transcription smart picker not setting appId and identifier params in the schedule request

## 1.0.8 – 2024-04-15

### Added

- OpenAPI specs
- Support for NC 30
- Developer and user docs @julien-nc [#57](https://github.com/nextcloud/assistant/pull/57) [#61](https://github.com/nextcloud/assistant/pull/61)
- Node and eslint workflows @kyteinsky [#60](https://github.com/nextcloud/assistant/pull/60)
- Add empty content when history is empty @julien-nc [#63](https://github.com/nextcloud/assistant/pull/63)

### Changed

- reset input/output form if the task type is changed by the user @julien-nc [#54](https://github.com/nextcloud/assistant/pull/54)

### Fixed

- create tmp folder to store docs as 0700 @kyteinsky [#64](https://github.com/nextcloud/assistant/pull/64)

## 1.0.7 – 2024-03-22

### Added

- Custom input form for Scoped Context Chat @kyteinsky [#45](https://github.com/nextcloud/assistant/pull/45)

### Changed

- Improve discoverability @julien-nc [#47](https://github.com/nextcloud/assistant/pull/47)
- Task history list now replaces the input form @julien-nc [#49](https://github.com/nextcloud/assistant/pull/49)

## 1.0.6 – 2024-03-08

### Fixed

- Include Php dependencies in release archive

## 1.0.5 – 2024-03-08

### Added

- Copy Writer feature
- Image generation and speech-to-text smart pickers
- Image generation and speech-to-text as tasks in the assistant itself
- Task history

## 1.0.3 – 2023-12-12

### Changed

- Use new runOrSchedule when trying to run a sync task

### Fixed

- Avoid initially selected task to be hidden in the menu
- Set default selected task on first use: free prompt

## 1.0.2 – 2023-11-20

### Added

- Input labels and result warning [#8](https://github.com/nextcloud/assistant/pull/8) @julien-nc

### Changed

- Implement synchronous workflow and ability to schedule if it's too long [#13](https://github.com/nextcloud/assistant/pull/13) @julien-nc
- Use `@nextcloud/vue` 8 @julien-nc
- Reimplement the task selector with inline buttons and action menu for overflowing ones [#3](https://github.com/nextcloud/assistant/pull/3) @julien-nc
- Set submit button label to "Submit request" when Free prompt is selected @julien-nc

### Fixed

- Fix top-right menu entry style [#4](https://github.com/nextcloud/assistant/issues/4) @julien-nc

## 1.0.1 – 2023-08-21

### Fixed

- Casing of app name

## 1.0.0 – 2023-08-10
### Added
* the app
