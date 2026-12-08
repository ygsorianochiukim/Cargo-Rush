function question(competency, prompt) {
  return { competency, prompt };
}

export const roles = {
  driver: {
    title: 'Driver',
    scenario: question('Safety judgment', 'During your pre-trip inspection, you find a defect that could make the truck unsafe. Dispatch says the delivery is urgent. Walk us through what you would do and what you would report.'),
  },
  dispatcher: {
    title: 'Dispatcher',
    scenario: question('Dispatch judgment', 'A truck breaks down and two deliveries are due that afternoon. How would you prioritize the work, coordinate a recovery, and keep people informed?'),
  },
  warehouse: {
    title: 'Warehouse or helper',
    scenario: question('Handling and safety', 'The shipment count and labels do not match the paperwork, and the loading team is ready to seal the truck. What would you do before it leaves?'),
  },
  office: {
    title: 'Office and operations',
    scenario: question('Operational judgment', 'A shipment record shows two different delivery dates and a customer is waiting for an update. How would you verify the information and respond?'),
  },
};

export function questionsFor(role, positionTitle = roles[role]?.title) {
  const specialty = Object.hasOwn(roles, role) ? role
    : /\bdriver\b/i.test(positionTitle) ? 'driver'
      : /\bdispatch(?:er)?\b/i.test(positionTitle) ? 'dispatcher'
        : /\b(?:warehouse|helper)\b/i.test(positionTitle) ? 'warehouse' : null;
  const scenario = specialty ? roles[specialty].scenario
    : question('Work judgment', `In the ${positionTitle} role, you notice important information is missing just before a task is due. How would you verify what you need, decide what to do next, and communicate the delay?`);

  return [
    question('Relevant experience', 'Tell us about a task you have done that relates to this position. What did you personally do and what was the result? You can use an example from work, school, training, or volunteering.'),
    scenario,
    question('Team communication', 'Describe a time you and a teammate disagreed on how to complete a task. How did you communicate and what happened next?'),
    question('Reliability and handover', 'You discover near the end of your shift that you cannot finish an important assignment. How would you hand it over and make sure it gets followed up?'),
  ];
}
